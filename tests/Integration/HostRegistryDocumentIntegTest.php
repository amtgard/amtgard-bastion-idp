<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegHttp;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;

/**
 * Identity registry M5: the public signed registry document over
 * HTTP — fetch without auth, verify the JWS against the published
 * JWKS (typ/aud separation, serial), suspended/removed present,
 * pending absent, ETag/304, and tamper rejection.
 */
final class HostRegistryDocumentIntegTest extends IntegTestCase
{
    /** @param array<string, string> $overrides @return array<string, string> */
    private function hostForm(array $overrides = []): array
    {
        return array_merge([
            'domain' => 'rhorho-staging.example.org',
            'display_name' => 'Rhorho (staging)',
            'community' => 'national',
            'environment' => 'staging',
            'status' => 'active',
            'status_reason' => 'admitted staging',
            'join_policy' => 'approval',
            'flarum_url' => 'https://rhorho-staging.example.org',
            'matrix_server_name' => 'matrix-staging.example.org',
            'matrix_homeserver_url' => 'https://matrix-staging.example.org',
            'mas_issuer' => 'https://mas-staging.example.org',
            'element_url' => 'https://element-staging.example.org',
            'admin_contact' => 'admin@example.org',
            'client_ids' => 'rhorho_flarum_staging',
            'signing_key_fingerprint' => '',
        ], $overrides);
    }

    public function testSignedDocumentFetchVerifyEtagAndTamper(): void
    {
        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->loginAdmin($adminHttp);
        $list = $adminHttp->get('/management/hosts');
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        $seeds = [
            [],
            ['domain' => 'suspended.example.org', 'display_name' => 'Suspended',
                'status' => 'suspended', 'status_reason' => 'federation incident'],
            ['domain' => 'removed.example.org', 'display_name' => 'Removed',
                'status' => 'removed', 'status_reason' => 'operator retired'],
            ['domain' => 'pending.example.org', 'display_name' => 'Pending',
                'status' => 'pending', 'status_reason' => 'awaiting review'],
        ];
        foreach ($seeds as $seed) {
            $create = $adminHttp->postForm('/management/hosts', array_merge(
                ['_csrf_token' => $csrf],
                $this->hostForm($seed),
            ));
            $this->assertStringContainsString(
                'success=host_created',
                $create->getHeaderLine('Location'),
                'create failed: ' . $create->getHeaderLine('Location'),
            );
        }

        // Public fetch: no session, JWS compact, serial ETag.
        $publicHttp = new IntegHttp($this->integBaseUrl());
        $document = $publicHttp->get('/.well-known/amtgard-host-registry.json');
        $this->assertSame(200, $document->getStatusCode(), (string) $document->getBody());
        $this->assertSame('application/jose', $document->getHeaderLine('Content-Type'));
        $this->assertSame('public, max-age=300', $document->getHeaderLine('Cache-Control'));
        $this->assertSame('"4"', $document->getHeaderLine('ETag'));
        $jws = trim((string) $document->getBody());
        $this->assertSame(2, substr_count($jws, '.'));

        [$headerSegment] = explode('.', $jws);
        $header = json_decode(
            (string) base64_decode(strtr($headerSegment, '-_', '+/'), true),
            true,
        );
        $this->assertSame('amtgard-host-registry+jwt', $header['typ'] ?? null);
        $this->assertContains($header['alg'] ?? null, ['ES256', 'RS256']);
        $this->assertNotEmpty($header['kid'] ?? null);

        // Verify against the published JWKS exactly as a consumer would.
        $jwksResponse = $publicHttp->get('/.well-known/jwks.json');
        $this->assertSame(200, $jwksResponse->getStatusCode());
        /** @var array<string, mixed> $jwks */
        $jwks = json_decode((string) $jwksResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $verified = JWT::decode($jws, JWK::parseKeySet($jwks));
        $this->assertSame('amtgard-host-registry', $verified->aud ?? null);
        $this->assertSame(4, $verified->serial ?? null);
        $this->assertSame(86400, ($verified->exp ?? 0) - ($verified->iat ?? 0));

        $discovery = $publicHttp->get('/.well-known/openid-configuration');
        /** @var array<string, mixed> $metadata */
        $metadata = json_decode((string) $discovery->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($metadata['issuer'] ?? '', $verified->iss ?? '');

        $hosts = array_column(
            json_decode((string) json_encode($verified->hosts), true),
            null,
            'domain',
        );
        $this->assertSame('active', $hosts['rhorho-staging.example.org']['status'] ?? null);
        $this->assertSame('staging', $hosts['rhorho-staging.example.org']['environment'] ?? null);
        $this->assertSame('suspended', $hosts['suspended.example.org']['status'] ?? null);
        $this->assertSame('removed', $hosts['removed.example.org']['status'] ?? null);
        $this->assertArrayNotHasKey('pending.example.org', $hosts);

        // ETag revalidation: current serial 304s, stale serial refetches.
        $notModified = $publicHttp->getWithHeaders(
            '/.well-known/amtgard-host-registry.json',
            ['If-None-Match' => '"4"'],
        );
        $this->assertSame(304, $notModified->getStatusCode());
        $this->assertSame('', (string) $notModified->getBody());
        $this->assertSame('"4"', $notModified->getHeaderLine('ETag'));

        $stale = $publicHttp->getWithHeaders(
            '/.well-known/amtgard-host-registry.json',
            ['If-None-Match' => '"3"'],
        );
        $this->assertSame(200, $stale->getStatusCode());

        // Tamper: re-encoded payload under the old signature must fail.
        [$headerPart, $payloadPart, $signaturePart] = explode('.', $jws);
        $payload = json_decode(
            (string) base64_decode(strtr($payloadPart, '-_', '+/'), true),
            true,
        );
        $payload['hosts'][] = [
            'domain' => 'evil.example.org', 'environment' => 'staging',
            'status' => 'active', 'join_policy' => 'open', 'client_ids' => [],
        ];
        $forged = $headerPart . '.'
            . rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=')
            . '.' . $signaturePart;
        $this->expectException(SignatureInvalidException::class);
        JWT::decode($forged, JWK::parseKeySet($jwks));
    }

    private function loginAdmin(IntegHttp $http): void
    {
        $loginPage = $http->get('/auth/login?expand=1');
        $this->assertSame(200, $loginPage->getStatusCode(), (string) $loginPage->getBody());
        $loginCsrf = $http->parseCsrfToken((string) $loginPage->getBody());
        $loginResponse = $http->postForm('/auth/login', [
            '_csrf_token' => $loginCsrf,
            'email' => IntegFixtures::ADMIN_EMAIL,
            'password' => IntegFixtures::PASSWORD,
        ]);
        $this->assertTrue(
            $http->isRedirectToPath($loginResponse, '/resources/profile'),
            'Expected profile redirect after login; location=' . $loginResponse->getHeaderLine('Location'),
        );
    }
}
