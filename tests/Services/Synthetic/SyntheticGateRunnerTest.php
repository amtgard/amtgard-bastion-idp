<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Synthetic;

use Amtgard\IdP\Services\Host\HostRegistryDocument;
use Amtgard\IdP\Services\Host\HostRegistryDocumentVerifier;
use Amtgard\IdP\Services\Synthetic\SyntheticEnvironmentGate;
use Amtgard\IdP\Services\Synthetic\SyntheticGateRunner;
use Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Tests\Support\OidcFixtureKeys;
use Amtgard\IdP\Utility\JwksFactory;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Fake IDP for gate-runner tests: discovery/JWKS/registry document
 * signed with the EC fixture key, login, authorize with optional
 * claim/approve interstitials, token, userinfo. Flags inject the
 * failure branch under test.
 */
final class FakeGateIdp
{
    public const BASE = 'https://idp-dev.amtgard.com';

    public bool $claimGate = false;
    public bool $approve = true;
    public string $failAt = '';
    /** @var list<string> */
    public array $requests = [];

    private bool $claimed = false;
    private bool $approved = false;
    private string $state = '';
    private string $nonce = '';

    public function client(): Client
    {
        $stack = HandlerStack::create(function (RequestInterface $request) {
            return $this->handle($request);
        });

        return new Client([
            'handler' => $stack,
            'cookies' => new CookieJar(),
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
    }

    private function handle(RequestInterface $request): FulfilledPromise|RejectedPromise
    {
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $this->requests[] = $method . ' ' . $path;

        if ($this->failAt === 'transport') {
            return new RejectedPromise(new ConnectException('down', $request));
        }

        return new FulfilledPromise(match (true) {
            $path === '/.well-known/openid-configuration' => $this->discovery(),
            $path === '/.well-known/jwks.json' => $this->jwks(),
            $path === '/.well-known/amtgard-host-registry.json' => $this->registryDocument(),
            $path === '/auth/login' && $method === 'GET' => $this->formPage(),
            $path === '/auth/login' => $this->loginPost(),
            $path === '/oauth/authorize' => $this->authorize($request),
            $path === '/resources/profile/identity' && $method === 'GET' => $this->claimPage(),
            $path === '/resources/profile/username' => $this->claimPost(),
            $path === '/oauth/approve' && $method === 'GET' => $this->approvePage(),
            $path === '/oauth/approve' => $this->approvePost(),
            $path === '/oauth/token' => $this->token(),
            $path === '/oauth/userinfo' => $this->userinfo(),
            default => new Response(404, [], 'not found'),
        });
    }

    private function discovery(): Response
    {
        if ($this->failAt === 'discovery_http') {
            return new Response(500);
        }
        $issuer = $this->failAt === 'discovery_issuer' ? 'https://example.org' : self::BASE;
        if ($this->failAt === 'discovery_json') {
            return new Response(200, ['Content-Type' => 'application/json'], 'not json');
        }

        return $this->json(['issuer' => $issuer]);
    }

    private function jwks(): Response
    {
        if ($this->failAt === 'jwks_empty') {
            return $this->json(['keys' => []]);
        }

        return $this->json(JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->document());
    }

    private function registryDocument(): Response
    {
        if ($this->failAt === 'registry_http') {
            return new Response(500);
        }
        $now = time();
        $jws = $this->sign([
            'iss' => self::BASE,
            'aud' => HostRegistryDocument::AUDIENCE,
            'serial' => 7,
            'iat' => $now,
            'exp' => $now + 3600,
            'hosts' => [],
        ], ['typ' => HostRegistryDocument::TYPE]);
        if ($this->failAt === 'registry_tampered') {
            $jws = substr($jws, 0, -2) . 'aa';
        }

        return new Response(200, ['Content-Type' => 'application/jose'], $jws);
    }

    private function formPage(): Response
    {
        if ($this->failAt === 'login_page_http') {
            return new Response(500);
        }
        if ($this->failAt === 'login_field') {
            return new Response(200, [], '<html>no form</html>');
        }

        return new Response(200, [], '<input name="_csrf_token" value="csrf-login">');
    }

    private function loginPost(): Response
    {
        if ($this->failAt === 'login_rejected') {
            return new Response(200, [], 'bad credentials');
        }

        return new Response(302, ['Location' => '/resources/profile']);
    }

    private function authorize(RequestInterface $request): Response
    {
        parse_str($request->getUri()->getQuery(), $query);
        if (isset($query['state'])) {
            $this->state = (string) $query['state'];
            $this->nonce = (string) ($query['nonce'] ?? '');
        }
        if ($this->failAt === 'authorize_no_redirect') {
            return new Response(200, [], 'error page');
        }
        if ($this->failAt === 'authorize_login') {
            return new Response(302, ['Location' => '/auth/login']);
        }
        if ($this->failAt === 'authorize_unexpected') {
            return new Response(302, ['Location' => '/somewhere/else']);
        }
        if ($this->claimGate && !$this->claimed) {
            return new Response(302, [
                'Location' => '/resources/profile/identity?return=' . urlencode('/oauth/authorize'),
            ]);
        }
        if ($this->approve && !$this->approved) {
            return new Response(302, ['Location' => '/oauth/approve']);
        }
        if ($this->failAt === 'authorize_error') {
            return new Response(302, ['Location' => self::BASE
                . '/synthetic-gate/callback?error=access_denied&state=' . $this->state]);
        }
        $state = $this->failAt === 'state_mismatch' ? 'wrong-state' : $this->state;
        $code = $this->failAt === 'code_missing' ? '' : 'code=auth-code&';

        return new Response(302, ['Location' => self::BASE
            . '/synthetic-gate/callback?' . $code . 'state=' . $state]);
    }

    private function claimPage(): Response
    {
        if ($this->failAt === 'claim_page_http') {
            return new Response(500);
        }

        return new Response(200, [], '<input name="_csrf_token" value="csrf-claim">'
            . '<input name="return_to" value="/oauth/authorize">');
    }

    private function claimPost(): Response
    {
        if ($this->failAt === 'claim_rejected') {
            return new Response(302, ['Location' => '/resources/profile?error=username_unavailable']);
        }
        if ($this->failAt !== 'claim_loop') {
            $this->claimed = true;
        }

        return new Response(302, ['Location' => '/oauth/authorize']);
    }

    private function approvePage(): Response
    {
        if ($this->failAt === 'approve_page_http') {
            return new Response(500);
        }

        return new Response(200, [], '<input name="_csrf_token" value="csrf-approve">'
            . '<input name="callback" value="/oauth/authorize">');
    }

    private function approvePost(): Response
    {
        if ($this->failAt === 'approve_rejected') {
            return new Response(302, ['Location' => '/resources/profile']);
        }
        $this->approved = true;

        return new Response(302, ['Location' => '/oauth/authorize']);
    }

    private function token(): Response
    {
        if ($this->failAt === 'token_http') {
            return new Response(400, [], '{"error":"invalid_grant"}');
        }
        $now = time();
        $idToken = $this->sign([
            'iss' => self::BASE,
            'aud' => 'synthetic_gate',
            'sub' => 'synthetic-uuid',
            'nonce' => $this->nonce,
            'preferred_username' => $this->failAt === 'id_token_username' ? 'someone-else' : 'synthetic-gate',
            'iat' => $now,
            'exp' => $now + 3600,
        ]);
        if ($this->failAt === 'id_token_tampered') {
            $idToken = substr($idToken, 0, -2) . 'aa';
        }
        $tokens = ['access_token' => 'access-token', 'id_token' => $idToken];
        if ($this->failAt === 'token_missing_id') {
            unset($tokens['id_token']);
        }

        return $this->json($tokens);
    }

    private function userinfo(): Response
    {
        if ($this->failAt === 'userinfo_http') {
            return new Response(401);
        }

        return $this->json([
            'sub' => 'synthetic-uuid',
            'preferred_username' => $this->failAt === 'userinfo_username' ? 'someone-else' : 'synthetic-gate',
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function sign(array $payload, ?array $head = null): string
    {
        return JWT::encode(
            $payload,
            OidcFixtureKeys::privateEcPem(),
            'ES256',
            JwksFactory::fromPublicKeyPem(OidcFixtureKeys::publicEcPem())->kid(),
            $head,
        );
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

/**
 * Identity registry M7: headless synthetic gate (design §7) —
 * authorize → claim gate first run → approve → token → userinfo,
 * preferred_username + JWKS signature, registry document verified.
 * Every step decision logs and is asserted.
 */
final class SyntheticGateRunnerTest extends TestCase
{
    private CapturedIdpLogging $capture;

    protected function setUp(): void
    {
        $this->capture = CapturedIdpLogging::create();
    }

    private function runner(FakeGateIdp $idp): SyntheticGateRunner
    {
        return new SyntheticGateRunner(
            new SyntheticEnvironmentGate($this->capture->idpLogging),
            new HostRegistryDocumentVerifier($this->capture->idpLogging),
            $this->capture->idpLogging,
            $idp->client(),
        );
    }

    private function config(array $overrides = []): SyntheticSeedConfig
    {
        return new SyntheticSeedConfig(
            $overrides['username'] ?? 'synthetic-gate',
            'synthetic@example.invalid',
            $overrides['password'] ?? 'gate-password',
            'synthetic_gate',
            $overrides['clientSecret'] ?? 'gateSecret123',
            FakeGateIdp::BASE . '/synthetic-gate/callback',
        );
    }

    private function assertDecisionLogged(string $channel, string $action, string $outcome): void
    {
        foreach ($this->capture->handler($channel)->getRecords() as $record) {
            if ($record->message === 'synthetic gate decision'
                && ($record->context['action'] ?? null) === $action
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("Missing gate decision log {$channel} {$action}/{$outcome}");
    }

    public function testGatePassesWithClaimGateAndApproveFirstRun(): void
    {
        $idp = new FakeGateIdp();
        $idp->claimGate = true;
        $result = $this->runner($idp)->run(FakeGateIdp::BASE, $this->config());

        $this->assertTrue($result->ok, $result->reason);
        $this->assertSame('passed', $result->reason);
        $this->assertSame('encountered', $result->checks['claim_gate']);
        $this->assertSame('encountered', $result->checks['approve']);
        $this->assertSame(7, $result->checks['registry_serial']);
        $this->assertSame('synthetic-gate', $result->checks['preferred_username']);
        $this->assertSame('verified', $result->checks['id_token_signature']);
        $this->assertSame('ok', $result->checks['userinfo']);
        $this->assertArrayNotHasKey('nonce', $result->checks);
        foreach ([
            ['discovery', 'ok'], ['jwks', 'ok'], ['registry_document', 'verified'],
            ['login', 'ok'], ['claim_gate', 'claimed'], ['approve', 'allowed'],
            ['authorize', 'code_captured'], ['token', 'ok'],
            ['id_token', 'verified'], ['userinfo', 'ok'], ['gate', 'passed'],
        ] as [$action, $outcome]) {
            $this->assertDecisionLogged('audit', $action, $outcome);
        }
        $encoded = (string) json_encode($result->checks);
        $this->assertStringNotContainsString('gate-password', $encoded);
        $this->assertStringNotContainsString('gateSecret123', $encoded);
        $this->assertStringNotContainsString('auth-code', $encoded);
        $this->assertStringNotContainsString('access-token', $encoded);
    }

    public function testGatePassesClaimedAndAlreadyConsented(): void
    {
        $idp = new FakeGateIdp();
        $idp->approve = false;
        $result = $this->runner($idp)->run(FakeGateIdp::BASE . '/', $this->config());

        $this->assertTrue($result->ok, $result->reason);
        $this->assertSame('not_encountered', $result->checks['claim_gate']);
        $this->assertSame('already_consented', $result->checks['approve']);
    }

    public function testBaseUrlCanonicalizedToIssuerOrigin(): void
    {
        // Path/query on the operator-supplied base are dropped; the
        // gate only ever talks to the validated issuer origin.
        $idp = new FakeGateIdp();
        $idp->approve = false;
        $result = $this->runner($idp)->run(FakeGateIdp::BASE . '/some/path?x=1', $this->config());
        $this->assertTrue($result->ok, $result->reason);
        $this->assertSame(FakeGateIdp::BASE, $result->checks['discovery_issuer']);

        // Scheme/port/host variants canonicalize, then fail the
        // discovery issuer pin against this fake's issuer.
        foreach ([
            'https://idp-dev.amtgard.com:443',
            'http://localhost:37087',
            'http://127.0.0.1:37087',
        ] as $base) {
            $variant = $this->runner(new FakeGateIdp())->run($base, $this->config());
            $this->assertFalse($variant->ok, $base);
            $this->assertSame('discovery_issuer_mismatch', $variant->reason, $base);
        }
    }

    public function testProdTargetAndMissingCredentialsRefusedBeforeHttp(): void
    {
        $idp = new FakeGateIdp();
        $prod = $this->runner($idp)->run('https://idp.amtgard.com', $this->config());
        $this->assertFalse($prod->ok);
        $this->assertSame('prod_issuer_forbidden', $prod->reason);
        $this->assertSame([], $idp->requests);
        $this->assertDecisionLogged('security', 'gate', 'prod_issuer_forbidden');

        $noPassword = $this->runner($idp)->run(FakeGateIdp::BASE, $this->config(['password' => '']));
        $this->assertSame('credentials_missing', $noPassword->reason);
        $noSecret = $this->runner($idp)->run(FakeGateIdp::BASE, $this->config(['clientSecret' => '']));
        $this->assertSame('credentials_missing', $noSecret->reason);
        $this->assertSame([], $idp->requests);
        $this->assertDecisionLogged('security', 'gate', 'credentials_missing');
    }

    public function testFailureBranches(): void
    {
        $cases = [
            ['transport', 'http_transport_error'],
            ['discovery_http', 'discovery_http_error'],
            ['discovery_json', 'discovery_invalid_json'],
            ['discovery_issuer', 'discovery_issuer_mismatch'],
            ['jwks_empty', 'jwks_empty'],
            ['registry_http', 'registry_document_http_error'],
            ['registry_tampered', 'registry_document_signature_invalid'],
            ['login_page_http', 'login_page_http_error'],
            ['login_field', 'login_field_missing'],
            ['login_rejected', 'login_rejected'],
            ['authorize_no_redirect', 'authorize_no_redirect'],
            ['authorize_login', 'authorize_not_authenticated'],
            ['authorize_unexpected', 'authorize_unexpected_redirect'],
            ['authorize_error', 'authorize_error_access_denied'],
            ['state_mismatch', 'authorize_state_mismatch'],
            ['code_missing', 'authorize_code_missing'],
            ['approve_page_http', 'approve_page_http_error'],
            ['approve_rejected', 'approve_rejected'],
            ['token_http', 'token_http_error'],
            ['token_missing_id', 'token_id_token_missing'],
            ['id_token_tampered', 'id_token_signature_invalid'],
            ['id_token_username', 'id_token_claims_mismatch'],
            ['userinfo_http', 'userinfo_http_error'],
            ['userinfo_username', 'userinfo_claims_mismatch'],
        ];
        foreach ($cases as [$failAt, $reason]) {
            $idp = new FakeGateIdp();
            $idp->failAt = $failAt;
            $result = $this->runner($idp)->run(FakeGateIdp::BASE, $this->config());
            $this->assertFalse($result->ok, $failAt);
            $this->assertSame($reason, $result->reason, $failAt);
            $this->assertDecisionLogged('security', 'gate', $reason);
        }
    }

    public function testClaimGateFailureBranches(): void
    {
        $cases = [
            ['claim_page_http', 'claim_page_http_error'],
            ['claim_rejected', 'claim_rejected'],
            ['claim_loop', 'authorize_redirect_loop'],
        ];
        foreach ($cases as [$failAt, $reason]) {
            $idp = new FakeGateIdp();
            $idp->claimGate = true;
            $idp->failAt = $failAt;
            $result = $this->runner($idp)->run(FakeGateIdp::BASE, $this->config());
            $this->assertFalse($result->ok, $failAt);
            $this->assertSame($reason, $result->reason, $failAt);
            $this->assertDecisionLogged('security', 'gate', $reason);
        }
    }
}
