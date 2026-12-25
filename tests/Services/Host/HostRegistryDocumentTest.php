<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Host;

use Amtgard\IdP\Controllers\HostRegistryDocumentController;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Services\Host\HostConflict;
use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Services\Host\HostRegistryDocument;
use Amtgard\IdP\Services\Host\HostRegistryDocumentInvalid;
use Amtgard\IdP\Services\Host\HostRegistryDocumentVerifier;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Tests\Support\OidcFixtureKeys;
use Amtgard\IdP\Utility\JwksFactory;
use Firebase\JWT\JWT;
use Lcobucci\JWT\Signer\Ecdsa\Sha256 as EcdsaSha256;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** In-memory host storage for document tests (same rules as schema). */
final class FakeDocumentHostRepository implements HostRepositoryInterface
{
    /** @var array<int, array<string, string|int|null>> */
    public array $rows = [];
    public int $serial = 0;
    private int $nextId = 1;

    public function listHosts(): array
    {
        $rows = array_values($this->rows);
        usort($rows, static fn (array $a, array $b): int =>
            [$a['environment'], $a['domain']] <=> [$b['environment'], $b['domain']]);

        return $rows;
    }

    public function findById(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function findByDomain(string $domain): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['domain'] === $domain) {
                return $row;
            }
        }

        return null;
    }

    public function insertHost(array $row): void
    {
        if ($this->findByDomain((string) $row['domain']) !== null) {
            throw new HostConflict('duplicate domain');
        }
        $row['id'] = $this->nextId++;
        $this->rows[(int) $row['id']] = $row;
    }

    public function updateHost(int $id, array $row): void
    {
        foreach ($row as $key => $value) {
            $this->rows[$id][$key] = $value;
        }
    }

    public function incrementSerial(string $updatedAt): int
    {
        return ++$this->serial;
    }

    public function currentSerial(): int
    {
        return $this->serial;
    }

    public function audit(?string $actorUserId, string $action, string $subject, array $details): void
    {
    }
}

/**
 * Identity registry M5: signed registry document builder, verifier
 * (typ/aud separation, tamper, rollback), allowlist derivation, and
 * the public controller's ETag/304 branches. Every decision branch
 * logs 'host registry document decision' and is asserted.
 */
final class HostRegistryDocumentTest extends TestCase
{
    private const ISSUER = 'https://idp-dev.amtgard.com';

    private FakeDocumentHostRepository $repo;
    private CapturedIdpLogging $capture;
    private HostRegistry $registry;
    private HostRegistryDocument $document;
    private HostRegistryDocumentVerifier $verifier;
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (['OAUTH_PRIVATE_KEY', 'OAUTH_PUBLIC_KEY'] as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? false;
        }
        $_ENV['OAUTH_PRIVATE_KEY'] = OidcFixtureKeys::privateEcKeyPath();
        $_ENV['OAUTH_PUBLIC_KEY'] = OidcFixtureKeys::publicEcKeyPath();

        $this->repo = new FakeDocumentHostRepository();
        $this->capture = CapturedIdpLogging::create();
        $this->registry = new HostRegistry($this->repo, $this->capture->idpLogging);
        $this->document = new HostRegistryDocument(
            $this->registry,
            $this->capture->idpLogging,
            new EcdsaSha256(),
            self::ISSUER . '/',
        );
        $this->verifier = new HostRegistryDocumentVerifier($this->capture->idpLogging);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
    }

    private function seedHosts(): void
    {
        $base = [
            'community' => 'national',
            'join_policy' => 'approval',
            'admin_contact' => 'admin@example.org',
        ];
        $seeds = [
            ['domain' => 'rhorho.example.org', 'display_name' => 'Rhorho',
                'environment' => 'prod', 'status' => 'active',
                'status_reason' => 'admitted', 'client_ids' => 'rhorho_flarum'],
            ['domain' => 'staging.example.org', 'display_name' => 'Staging',
                'environment' => 'staging', 'status' => 'active',
                'status_reason' => 'admitted staging'],
            ['domain' => 'suspended.example.org', 'display_name' => 'Suspended',
                'environment' => 'prod', 'status' => 'suspended',
                'status_reason' => 'federation incident'],
            ['domain' => 'removed.example.org', 'display_name' => 'Removed',
                'environment' => 'prod', 'status' => 'removed',
                'status_reason' => 'operator retired'],
            ['domain' => 'pending.example.org', 'display_name' => 'Pending',
                'environment' => 'prod', 'status' => 'pending',
                'status_reason' => 'awaiting review'],
        ];
        foreach ($seeds as $seed) {
            $result = $this->registry->create(null, array_merge($base, $seed));
            $this->assertTrue($result->ok, $result->reason);
        }
    }

    /** @return array<string, mixed> */
    private function jwks(): array
    {
        return JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->document();
    }

    /** @param array<string, mixed> $payload */
    private function sign(array $payload, ?string $kid = null, ?array $head = null): string
    {
        $kid ??= JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->kid();

        return JWT::encode(
            $payload,
            OidcFixtureKeys::privateEcPem(),
            'ES256',
            $kid === '' ? null : $kid,
            $head ?? ['typ' => HostRegistryDocument::TYPE],
        );
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        $now = time();

        return array_merge([
            'iss' => self::ISSUER,
            'aud' => HostRegistryDocument::AUDIENCE,
            'serial' => 7,
            'iat' => $now,
            'exp' => $now + HostRegistryDocument::TTL_SECONDS,
            'hosts' => [[
                'domain' => 'rhorho.example.org',
                'environment' => 'prod',
                'status' => 'active',
                'join_policy' => 'open',
                'client_ids' => ['rhorho_flarum'],
            ]],
        ], $overrides);
    }

    private function assertDecisionLogged(string $action, string $outcome, ?string $reason = null): void
    {
        foreach ($this->capture->handler('audit')->getRecords() as $record) {
            if ($record->message === 'host registry document decision'
                && ($record->context['action'] ?? null) === $action
                && ($record->context['outcome'] ?? null) === $outcome
                && ($reason === null || ($record->context['reason'] ?? null) === $reason)) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("Missing decision log action={$action} outcome={$outcome} reason=" . ($reason ?? '-'));
    }

    private function assertRejected(string $jws, string $reason, ?int $minimumSerial = null): void
    {
        try {
            $this->verifier->verify($jws, $this->jwks(), self::ISSUER, $minimumSerial);
            $this->fail("Expected rejection {$reason}");
        } catch (HostRegistryDocumentInvalid $e) {
            $this->assertSame($reason, $e->reason);
        }
        $this->assertDecisionLogged('verify', 'rejected', $reason);
    }

    public function testBuildSignsPublishedHostsAndVerifiesAgainstJwks(): void
    {
        $this->seedHosts();
        $now = time();
        $built = $this->document->build($now);

        $this->assertSame(5, $built['serial']);
        $this->assertSame('"5"', $built['etag']);
        $this->assertSame(self::ISSUER, $built['payload']['iss']);
        $this->assertSame(HostRegistryDocument::AUDIENCE, $built['payload']['aud']);
        $this->assertSame($now, $built['payload']['iat']);
        $this->assertSame($now + 86400, $built['payload']['exp']);

        $domains = array_column($built['payload']['hosts'], 'domain');
        $this->assertContains('rhorho.example.org', $domains);
        $this->assertContains('suspended.example.org', $domains);
        $this->assertContains('removed.example.org', $domains);
        $this->assertNotContains('pending.example.org', $domains);
        $byDomain = array_column($built['payload']['hosts'], null, 'domain');
        $this->assertSame('suspended', $byDomain['suspended.example.org']['status']);
        $this->assertSame(['rhorho_flarum'], $byDomain['rhorho.example.org']['client_ids']);
        $this->assertArrayNotHasKey('id', $byDomain['rhorho.example.org']);
        $this->assertDecisionLogged('build', 'signed');

        [$headerSegment] = explode('.', $built['jws']);
        $header = json_decode(
            (string) base64_decode(strtr($headerSegment, '-_', '+/'), true),
            true,
        );
        $this->assertSame(HostRegistryDocument::TYPE, $header['typ']);
        $this->assertSame('ES256', $header['alg']);
        $this->assertSame(
            JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->kid(),
            $header['kid'],
        );

        $verified = $this->verifier->verify($built['jws'], $this->jwks(), self::ISSUER, 5);
        $this->assertSame(5, $verified['serial']);
        $this->assertCount(4, $verified['hosts']);
        $this->assertDecisionLogged('verify', 'verified');

        // Allowlist: prod active only, local subtraction sovereign,
        // staging never in prod, suspended/removed dropped.
        $this->assertSame(
            ['rhorho.example.org'],
            $this->verifier->allowlistDomains($verified, 'prod'),
        );
        $this->assertSame(
            [],
            $this->verifier->allowlistDomains($verified, 'prod', ['RHORHO.example.org.']),
        );
        $this->assertSame(
            ['staging.example.org'],
            $this->verifier->allowlistDomains($verified, 'staging'),
        );
        $this->assertDecisionLogged('allowlist', 'derived');
    }

    public function testEmptyRegistryDocumentVerifies(): void
    {
        $built = $this->document->build();
        $this->assertSame(0, $built['serial']);
        $this->assertSame('"0"', $built['etag']);
        $this->assertSame([], $built['payload']['hosts']);
        $verified = $this->verifier->verify($built['jws'], $this->jwks(), self::ISSUER);
        $this->assertSame([], $this->verifier->allowlistDomains($verified, 'prod'));
    }

    public function testTamperedPayloadAndSignatureAreRejected(): void
    {
        $this->seedHosts();
        $jws = $this->document->build()['jws'];
        [$header, $payloadSegment, $signature] = explode('.', $jws);

        // Re-encoded payload (attacker adds a host) under the old signature.
        $payload = json_decode(
            (string) base64_decode(strtr($payloadSegment, '-_', '+/'), true),
            true,
        );
        $payload['hosts'][] = [
            'domain' => 'evil.example.org', 'environment' => 'prod',
            'status' => 'active', 'join_policy' => 'open', 'client_ids' => [],
        ];
        $forgedPayload = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $this->assertRejected("{$header}.{$forgedPayload}.{$signature}", 'signature_invalid');

        // Flipped signature character.
        $flipped = ($signature[0] === 'A' ? 'B' : 'A') . substr($signature, 1);
        $this->assertRejected("{$header}.{$payloadSegment}.{$flipped}", 'signature_invalid');
    }

    public function testTypAndAudSeparationFromIdTokens(): void
    {
        // An id_token-shaped JWT (typ JWT, aud = client) signed with the
        // same key must never verify as a registry document.
        $idTokenLike = JWT::encode(
            ['iss' => self::ISSUER, 'aud' => 'rhorho_flarum', 'sub' => 'user-1',
                'iat' => time(), 'exp' => time() + 3600],
            OidcFixtureKeys::privateEcPem(),
            'ES256',
            JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->kid(),
        );
        $this->assertRejected($idTokenLike, 'unexpected_typ');

        // Right typ, wrong aud.
        $this->assertRejected(
            $this->sign($this->payload(['aud' => 'rhorho_flarum'])),
            'unexpected_aud',
        );
        // Right typ/aud, wrong issuer.
        $this->assertRejected(
            $this->sign($this->payload(['iss' => 'https://evil.example.org'])),
            'unexpected_iss',
        );
    }

    public function testHeaderRejections(): void
    {
        $this->assertRejected('not-a-jws', 'malformed_jws');
        $this->assertRejected('!!!.e30.signature', 'malformed_header');
        $this->assertRejected($this->sign($this->payload(), ''), 'missing_kid');
        $this->assertRejected($this->sign($this->payload(), 'unknown-kid'), 'unknown_kid');

        $hs256 = JWT::encode(
            $this->payload(),
            'shared-secret-shared-secret-32chars',
            'HS256',
            JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->kid(),
            ['typ' => HostRegistryDocument::TYPE],
        );
        $this->assertRejected($hs256, 'unexpected_alg');
    }

    public function testStrictHeaderAndHostEntryRejections(): void
    {
        // crit / key-location headers are never accepted.
        foreach (['crit' => ['exp'], 'jku' => 'https://evil.example.org/jwks', 'x5u' => 'https://evil.example.org/cert'] as $name => $value) {
            $jws = $this->sign($this->payload(), null, [
                'typ' => HostRegistryDocument::TYPE, $name => $value,
            ]);
            $this->assertRejected($jws, 'unexpected_header_' . $name);
        }
        // Duplicate host domains.
        $host = [
            'domain' => 'rhorho.example.org', 'environment' => 'prod',
            'status' => 'active', 'join_policy' => 'open', 'client_ids' => [],
        ];
        $this->assertRejected(
            $this->sign($this->payload(['hosts' => [$host, $host]])),
            'duplicate_host_domain',
        );
        // Suspended/removed without status_reason.
        foreach (['suspended', 'removed'] as $status) {
            $entry = array_merge($host, ['status' => $status]);
            $this->assertRejected(
                $this->sign($this->payload(['hosts' => [$entry]])),
                'missing_status_reason',
            );
        }
    }

    public function testPayloadRejections(): void
    {
        $now = time();
        $this->assertRejected($this->sign($this->payload(['serial' => -1])), 'invalid_serial');
        $this->assertRejected(
            $this->sign($this->payload(['serial' => 3])),
            'serial_rollback',
            minimumSerial: 4,
        );
        $this->assertRejected(
            $this->sign($this->payload(['iat' => $now + 0.5])),
            'invalid_timestamps',
        );
        $this->assertRejected(
            $this->sign($this->payload(['iat' => $now - 90000, 'exp' => $now - 3600])),
            'expired',
        );
        // Verifier clock beyond exp (decode still passes at real time).
        try {
            $this->verifier->verify(
                $this->sign($this->payload()),
                $this->jwks(),
                self::ISSUER,
                null,
                $now + 90000,
            );
            $this->fail('Expected expired rejection');
        } catch (HostRegistryDocumentInvalid $e) {
            $this->assertSame('expired', $e->reason);
        }
        $this->assertDecisionLogged('verify', 'rejected', 'expired');

        $this->assertRejected(
            $this->sign($this->payload(['iat' => $now + 3600, 'exp' => $now + 7200])),
            'not_yet_valid',
        );
        $this->assertRejected(
            $this->sign($this->payload(['exp' => $now + 90000])),
            'invalid_lifetime',
        );
        $this->assertRejected(
            $this->sign($this->payload(['hosts' => 'rhorho.example.org'])),
            'invalid_hosts',
        );
        // A pending entry means the document is not from this registry.
        $this->assertRejected(
            $this->sign($this->payload(['hosts' => [[
                'domain' => 'pending.example.org', 'environment' => 'prod',
                'status' => 'pending', 'join_policy' => 'open', 'client_ids' => [],
            ]]])),
            'invalid_host_entry',
        );
        $this->assertRejected(
            $this->sign($this->payload(['hosts' => [[
                'domain' => 'not a domain', 'environment' => 'prod',
                'status' => 'active', 'join_policy' => 'open', 'client_ids' => [42],
            ]]])),
            'invalid_host_entry',
        );
    }

    public function testControllerServesJwsAndHonoursIfNoneMatch(): void
    {
        $this->seedHosts();
        $controller = new HostRegistryDocumentController(
            $this->document,
            $this->capture->idpLogging,
        );
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $path = '/.well-known/amtgard-host-registry.json';

        $served = $controller->show($factory->createServerRequest('GET', $path), $responses->createResponse());
        $this->assertSame(200, $served->getStatusCode());
        $this->assertSame('application/jose', $served->getHeaderLine('Content-Type'));
        $this->assertSame('public, max-age=300', $served->getHeaderLine('Cache-Control'));
        $this->assertSame('"5"', $served->getHeaderLine('ETag'));
        $verified = $this->verifier->verify((string) $served->getBody(), $this->jwks(), self::ISSUER);
        $this->assertSame(5, $verified['serial']);
        $this->assertDecisionLogged('serve', 'served');

        foreach (['"5"', 'W/"5"', '"4", "5"', '*'] as $ifNoneMatch) {
            $notModified = $controller->show(
                $factory->createServerRequest('GET', $path)
                    ->withHeader('If-None-Match', $ifNoneMatch),
                $responses->createResponse(),
            );
            $this->assertSame(304, $notModified->getStatusCode(), $ifNoneMatch);
            $this->assertSame('', (string) $notModified->getBody());
            $this->assertSame('"5"', $notModified->getHeaderLine('ETag'));
            $this->assertSame('public, max-age=300', $notModified->getHeaderLine('Cache-Control'));
        }
        $this->assertDecisionLogged('serve', 'not_modified');

        $stale = $controller->show(
            $factory->createServerRequest('GET', $path)->withHeader('If-None-Match', '"4"'),
            $responses->createResponse(),
        );
        $this->assertSame(200, $stale->getStatusCode());
        $this->assertNotSame('', (string) $stale->getBody());
    }

    public function testRouteIsPublicGet(): void
    {
        $app = \Slim\Factory\AppFactory::create();
        (require dirname(__DIR__, 3) . '/config/routes.php')($app);
        $route = $app->getRouteCollector()->getNamedRoute('host_registry.document');
        $this->assertSame(['GET'], $route->getMethods());
        $this->assertSame('/.well-known/amtgard-host-registry.json', $route->getPattern());
        $this->assertSame([HostRegistryDocumentController::class, 'show'], $route->getCallable());
        $this->assertSame([], $route->getGroups());
    }
}
