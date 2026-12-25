<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegHttp;

/**
 * Identity registry M1: claim flow + availability, authoritative
 * preferred_username in id_token/userinfo without the profile scope,
 * authorization JWT claim, and admin username management.
 */
final class UsernameRegistryIntegTest extends IntegTestCase
{
    public function testClaimFlowAvailabilityAndProfileCard(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);

        // Main profile carries only the bottom link; the blocks live on
        // the secondary identity page.
        $profile = $http->get('/resources/profile');
        $this->assertSame(200, $profile->getStatusCode(), (string) $profile->getBody());
        $this->assertStringContainsString('/resources/profile/identity', (string) $profile->getBody());
        $this->assertStringNotContainsString('Claim Username', (string) $profile->getBody());

        $this->assertAvailability($http, 'x', false, 'invalid');
        $this->assertAvailability($http, 'admin', false, 'unavailable');
        $this->assertAvailability($http, 'integ-player', true, 'ok');

        $claimPage = $http->get('/resources/profile/identity');
        $this->assertSame(200, $claimPage->getStatusCode(), (string) $claimPage->getBody());
        $this->assertStringContainsString('Canonical Username', (string) $claimPage->getBody());
        $this->assertStringContainsString('Claim Username', (string) $claimPage->getBody());
        $csrf = $http->parseCsrfToken((string) $claimPage->getBody());

        $claim = $http->postForm('/resources/profile/username', [
            '_csrf_token' => $csrf,
            'username' => 'Integ-Player',
        ]);
        $this->assertTrue(
            $http->isRedirectToPath($claim, '/resources/profile/identity'),
            'Claim must redirect to identity page; location=' . $claim->getHeaderLine('Location'),
        );
        $this->assertStringContainsString('success=username_claimed', $claim->getHeaderLine('Location'));

        $identityAfter = $http->get('/resources/profile/identity');
        $this->assertStringContainsString('integ-player', (string) $identityAfter->getBody());
        $this->assertStringNotContainsString('permanent handle', (string) $identityAfter->getBody());

        // Idempotent re-submit of the same name; a different name is rejected.
        $claimPageAfter = $http->get('/resources/profile/identity');
        $this->assertStringContainsString('integ-player', (string) $claimPageAfter->getBody());
        $csrfAfter = $http->parseCsrfToken((string) $claimPageAfter->getBody());
        $rename = $http->postForm('/resources/profile/username', [
            '_csrf_token' => $csrfAfter,
            'username' => 'integ-other',
        ]);
        $this->assertStringContainsString(
            'error=username_already_claimed',
            $rename->getHeaderLine('Location'),
        );

        // Another user sees the claimed name as collapsed unavailable.
        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);
        $this->assertAvailability($adminHttp, 'integ-player', false, 'unavailable');
    }

    public function testPreferredUsernameInIdTokenUserinfoAndAuthorizationJwtWithoutProfileScope(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);
        $this->claimUsername($http, 'integ-player');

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

        $idTokenClaims = $this->jwtPayload((string) $tokens['id_token']);
        $this->assertSame('integ-player', $idTokenClaims['preferred_username'] ?? null);

        $userinfo = $tokenHttp->getWithBearerToken('/oauth/userinfo', (string) $tokens['access_token']);
        $this->assertSame(200, $userinfo->getStatusCode(), (string) $userinfo->getBody());
        /** @var array<string, mixed> $userinfoBody */
        $userinfoBody = json_decode((string) $userinfo->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('integ-player', $userinfoBody['preferred_username'] ?? null);
        $this->assertArrayNotHasKey('name', $userinfoBody);
        $this->assertArrayNotHasKey('email', $userinfoBody);

        $jwtResponse = $http->get('/resources/jwt');
        $this->assertSame(200, $jwtResponse->getStatusCode(), (string) $jwtResponse->getBody());
        /** @var array<string, mixed> $jwtBody */
        $jwtBody = json_decode((string) $jwtResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $authorizationClaims = $this->jwtPayload((string) $jwtBody['jwt']);
        $this->assertSame('integ-player', $authorizationClaims['preferred_username'] ?? null);
        $this->assertSame('integ-player', $authorizationClaims['orkuser'] ?? null);

        $validate = $http->getWithBearerToken('/resources/validate', (string) $jwtBody['jwt']);
        $this->assertSame(200, $validate->getStatusCode(), (string) $validate->getBody());
    }

    public function testManagementRenameReserveReleaseAndNonAdminDenied(): void
    {
        $playerHttp = new IntegHttp($this->integBaseUrl());
        $this->login($playerHttp, IntegFixtures::PLAYER_EMAIL);
        $this->claimUsername($playerHttp, 'integ-player');

        $denied = $playerHttp->get('/management/usernames');
        $this->assertTrue(
            $playerHttp->isRedirectToPath($denied, '/resources/profile'),
            'Non-admin must be denied management usernames; location=' . $denied->getHeaderLine('Location'),
        );

        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);

        $list = $adminHttp->get('/management/usernames?q=integ-player');
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        $this->assertStringContainsString('integ-player', (string) $list->getBody());
        $this->assertStringContainsString('claimed', (string) $list->getBody());
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        $rename = $adminHttp->postForm('/management/usernames/integ-player/rename', [
            '_csrf_token' => $csrf,
            'new_username' => 'integ-renamed',
            'note' => 'integ rename test',
        ]);
        $this->assertStringContainsString('success=username_renamed', $rename->getHeaderLine('Location'));

        // Tombstoned old name is unavailable forever; new name shows on identity page.
        $this->assertAvailability($playerHttp, 'integ-player', false, 'unavailable');
        $identity = $playerHttp->get('/resources/profile/identity');
        $this->assertStringContainsString('integ-renamed', (string) $identity->getBody());

        $listAfter = $adminHttp->get('/management/usernames?q=integ-');
        $this->assertStringContainsString('tombstoned', (string) $listAfter->getBody());
        $csrf = $adminHttp->parseCsrfToken((string) $listAfter->getBody());

        $reserve = $adminHttp->postForm('/management/usernames/reserve', [
            '_csrf_token' => $csrf,
            'username' => 'integ-kingdom',
            'note' => 'kingdom name',
        ]);
        $this->assertStringContainsString('success=username_reserved', $reserve->getHeaderLine('Location'));
        $this->assertAvailability($playerHttp, 'integ-kingdom', false, 'unavailable');

        $listReserved = $adminHttp->get('/management/usernames?q=integ-kingdom');
        $csrf = $adminHttp->parseCsrfToken((string) $listReserved->getBody());
        $release = $adminHttp->postForm('/management/usernames/integ-kingdom/release', [
            '_csrf_token' => $csrf,
            'note' => 'no longer needed',
        ]);
        $this->assertStringContainsString('success=username_released', $release->getHeaderLine('Location'));
        $this->assertAvailability($playerHttp, 'integ-kingdom', true, 'ok');
    }

    private function assertAvailability(IntegHttp $http, string $username, bool $available, string $reason): void
    {
        $response = $http->get('/resources/profile/username/availability?username=' . rawurlencode($username));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($available, $body['available'] ?? null, $username);
        $this->assertSame($reason, $body['reason'] ?? null, $username);
    }

    private function claimUsername(IntegHttp $http, string $username): void
    {
        $claimPage = $http->get('/resources/profile/identity');
        $this->assertSame(200, $claimPage->getStatusCode(), (string) $claimPage->getBody());
        $csrf = $http->parseCsrfToken((string) $claimPage->getBody());
        $claim = $http->postForm('/resources/profile/username', [
            '_csrf_token' => $csrf,
            'username' => $username,
        ]);
        $this->assertStringContainsString(
            'success=username_claimed',
            $claim->getHeaderLine('Location'),
            'Claim failed for ' . $username,
        );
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
        $state = 'integ-username-' . bin2hex(random_bytes(4));
        $authorizePath = '/oauth/authorize?' . http_build_query([
            'client_id' => IntegFixtures::CONFIDENTIAL_CLIENT_ID,
            'redirect_uri' => IntegFixtures::CONFIDENTIAL_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
            'nonce' => 'integ-username-nonce',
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
