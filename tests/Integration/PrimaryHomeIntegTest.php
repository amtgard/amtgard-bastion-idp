<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegHttp;

/**
 * Identity registry M6: primary-home preference over HTTP — set/clear,
 * private never emitted, public claim in id_token/userinfo, inactive
 * host rejected at selection and omitted (preference retained) after
 * suspension. Routing only: no membership/rights semantics.
 */
final class PrimaryHomeIntegTest extends IntegTestCase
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
            'status_reason' => 'seeded active by operator',
            'join_policy' => 'approval',
            'flarum_url' => 'https://rhorho-staging.example.org',
            'matrix_server_name' => '',
            'matrix_homeserver_url' => '',
            'mas_issuer' => '',
            'element_url' => '',
            'admin_contact' => 'admin@example.org',
            'client_ids' => '',
            'signing_key_fingerprint' => '',
        ], $overrides);
    }

    public function testPrimaryHomeVisibilityMatrixAndSuspendedHost(): void
    {
        // Admin seeds one active and one suspended host.
        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);
        $list = $adminHttp->get('/management/hosts');
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        $create = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm(),
        ));
        $this->assertStringContainsString('success=host_created', $create->getHeaderLine('Location'));
        $list = $adminHttp->get('/management/hosts');
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());
        $activeHostId = $this->hostIdsFrom((string) $list->getBody())[0];

        $createSuspended = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm([
                'domain' => 'suspended-staging.example.org',
                'display_name' => 'Suspended (staging)',
                'status' => 'suspended',
                'status_reason' => 'federation incident',
                'flarum_url' => 'https://suspended-staging.example.org',
            ]),
        ));
        $this->assertStringContainsString(
            'success=host_created',
            $createSuspended->getHeaderLine('Location'),
        );
        $list = $adminHttp->get('/management/hosts');
        $hostIds = $this->hostIdsFrom((string) $list->getBody());
        $this->assertCount(2, $hostIds);
        // Ordered by environment, domain: rhorho-staging before suspended-staging.
        $this->assertSame($activeHostId, $hostIds[0]);
        $suspendedHostId = $hostIds[1];

        // Player identity page offers only the active host.
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);
        $profile = $http->get('/resources/profile/identity');
        $this->assertSame(200, $profile->getStatusCode(), (string) $profile->getBody());
        $this->assertStringContainsString('Primary Home', (string) $profile->getBody());
        $this->assertStringContainsString('rhorho-staging.example.org', (string) $profile->getBody());
        $this->assertStringNotContainsString(
            'suspended-staging.example.org',
            (string) $profile->getBody(),
        );
        $this->assertStringNotContainsString(
            'does not join you to that host or grant any rights',
            (string) $profile->getBody(),
        );

        // Selecting the suspended host is rejected.
        $csrf = $http->parseCsrfToken((string) $profile->getBody());
        $rejected = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => (string) $suspendedHostId,
            'primary_home_visibility' => 'public',
        ]);
        $this->assertStringContainsString(
            'error=primary_home_host_not_active',
            $rejected->getHeaderLine('Location'),
        );

        // Private preference: stored, never emitted.
        $profile = $http->get('/resources/profile/identity');
        $csrf = $http->parseCsrfToken((string) $profile->getBody());
        $setPrivate = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => (string) $activeHostId,
            'primary_home_visibility' => 'private',
        ]);
        $this->assertStringContainsString(
            'success=primary_home_updated',
            $setPrivate->getHeaderLine('Location'),
        );
        [$idClaims, $userinfo] = $this->idTokenAndUserinfoClaims($http);
        $this->assertArrayNotHasKey('amtgard_primary_home', $idClaims);
        $this->assertArrayNotHasKey('amtgard_primary_home', $userinfo);

        // Public preference: domain claim in id_token and userinfo,
        // without the profile scope.
        $profile = $http->get('/resources/profile/identity');
        $csrf = $http->parseCsrfToken((string) $profile->getBody());
        $setPublic = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => (string) $activeHostId,
            'primary_home_visibility' => 'public',
        ]);
        $this->assertStringContainsString(
            'success=primary_home_updated',
            $setPublic->getHeaderLine('Location'),
        );
        [$idClaims, $userinfo] = $this->idTokenAndUserinfoClaims($http);
        $this->assertSame('rhorho-staging.example.org', $idClaims['amtgard_primary_home'] ?? null);
        $this->assertSame('rhorho-staging.example.org', $userinfo['amtgard_primary_home'] ?? null);

        // Admin suspends the host: claim omitted, preference retained.
        $list = $adminHttp->get('/management/hosts');
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());
        $suspend = $adminHttp->postForm('/management/hosts/' . $activeHostId, array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm([
                'status' => 'suspended',
                'status_reason' => 'federation incident',
            ]),
        ));
        $this->assertStringContainsString('success=host_updated', $suspend->getHeaderLine('Location'));

        [$idClaims, $userinfo] = $this->idTokenAndUserinfoClaims($http);
        $this->assertArrayNotHasKey('amtgard_primary_home', $idClaims);
        $this->assertArrayNotHasKey('amtgard_primary_home', $userinfo);

        $profile = $http->get('/resources/profile/identity');
        $this->assertStringContainsString('currently suspended', (string) $profile->getBody());
        $this->assertStringContainsString('Your preference is kept', (string) $profile->getBody());

        // Visibility toggle with the retained suspended host succeeds.
        $csrf = $http->parseCsrfToken((string) $profile->getBody());
        $toggle = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => (string) $activeHostId,
            'primary_home_visibility' => 'private',
        ]);
        $this->assertStringContainsString(
            'success=primary_home_updated',
            $toggle->getHeaderLine('Location'),
        );

        // Clear removes the preference.
        $profile = $http->get('/resources/profile/identity');
        $csrf = $http->parseCsrfToken((string) $profile->getBody());
        $clear = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => '',
            'primary_home_visibility' => 'private',
        ]);
        $this->assertStringContainsString(
            'success=primary_home_cleared',
            $clear->getHeaderLine('Location'),
        );
        [$idClaims, $userinfo] = $this->idTokenAndUserinfoClaims($http);
        $this->assertArrayNotHasKey('amtgard_primary_home', $idClaims);
        $this->assertArrayNotHasKey('amtgard_primary_home', $userinfo);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     *         id_token claims and userinfo body for an openid-only grant
     */
    private function idTokenAndUserinfoClaims(IntegHttp $http): array
    {
        $code = $this->captureAuthorizationCode($http, 'openid');
        $tokenHttp = new IntegHttp($this->integBaseUrl());
        $tokenResponse = $tokenHttp->postFormWithBasicAuth('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => IntegFixtures::CONFIDENTIAL_REDIRECT_URI,
        ], IntegFixtures::CONFIDENTIAL_CLIENT_ID, IntegFixtures::CONFIDENTIAL_CLIENT_SECRET);
        $this->assertSame(200, $tokenResponse->getStatusCode(), (string) $tokenResponse->getBody());
        /** @var array<string, mixed> $tokens */
        $tokens = json_decode((string) $tokenResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsString($tokens['access_token'] ?? null);
        $this->assertIsString($tokens['id_token'] ?? null);

        $userinfo = $tokenHttp->getWithBearerToken('/oauth/userinfo', (string) $tokens['access_token']);
        $this->assertSame(200, $userinfo->getStatusCode(), (string) $userinfo->getBody());
        /** @var array<string, mixed> $userinfoBody */
        $userinfoBody = json_decode((string) $userinfo->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return [$this->jwtPayload((string) $tokens['id_token']), $userinfoBody];
    }

    /** @return list<int> */
    private function hostIdsFrom(string $body): array
    {
        preg_match_all('#action="/management/hosts/(\d+)"#', $body, $matches);
        $this->assertNotSame([], $matches[1]);

        return array_map('intval', $matches[1]);
    }

    private function login(IntegHttp $http, string $email): void
    {
        $loginPage = $http->get('/auth/login?expand=1');
        $this->assertSame(200, $loginPage->getStatusCode(), (string) $loginPage->getBody());
        $loginCsrf = $http->parseCsrfToken((string) $loginPage->getBody());
        $loginResponse = $http->postForm('/auth/login', [
            '_csrf_token' => $loginCsrf,
            'email' => $email,
            'password' => IntegFixtures::PASSWORD,
        ]);
        $this->assertTrue(
            $http->isRedirectToPath($loginResponse, '/resources/profile'),
            'Expected profile redirect after login; location=' . $loginResponse->getHeaderLine('Location'),
        );
    }

    private function captureAuthorizationCode(IntegHttp $http, string $scope): string
    {
        $state = 'integ-primary-home-' . bin2hex(random_bytes(4));
        $authorizePath = '/oauth/authorize?' . http_build_query([
            'client_id' => IntegFixtures::CONFIDENTIAL_CLIENT_ID,
            'redirect_uri' => IntegFixtures::CONFIDENTIAL_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
            'nonce' => 'integ-primary-home-nonce',
        ]);

        $authorize = $http->get($authorizePath);
        if ($http->isRedirectToPath($authorize, '/oauth/approve')) {
            $approvePage = $http->get($authorize->getHeaderLine('Location'));
            $this->assertSame(200, $approvePage->getStatusCode(), (string) $approvePage->getBody());
            $approveCsrf = $http->parseCsrfToken((string) $approvePage->getBody());
            $callback = $http->parseHiddenField((string) $approvePage->getBody(), 'callback');
            $allow = $http->postForm('/oauth/approve', [
                '_csrf_token' => $approveCsrf,
                'callback' => $callback,
                'action' => 'allow',
            ]);
            $this->assertTrue(
                $http->isRedirectToPath($allow, '/oauth/authorize'),
                'Allow must resume authorize; location=' . $allow->getHeaderLine('Location'),
            );
            $authorize = $http->get('/oauth/authorize');
        }

        $this->assertContains($authorize->getStatusCode(), [301, 302]);
        $callbackLocation = $http->redirectLocation($authorize);
        $this->assertNotNull($callbackLocation);
        $query = [];
        parse_str((string) parse_url($callbackLocation, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null);
        $code = $query['code'] ?? null;
        $this->assertIsString($code);
        $this->assertNotSame('', $code);

        return $code;
    }

    /** @return array<string, mixed> */
    private function jwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts);
        $payload = json_decode(
            (string) base64_decode(strtr($parts[1], '-_', '+/')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($payload);

        return $payload;
    }
}
