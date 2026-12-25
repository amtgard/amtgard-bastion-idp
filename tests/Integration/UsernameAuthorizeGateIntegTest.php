<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegHttp;

/**
 * Identity registry M2: clients.requires_username_claim authorize gate
 * (design §3.3). Gated client blocks unclaimed users at the claim page,
 * claiming resumes authorize to approve/finalize with code+state, claimed
 * users and unflagged clients are unaffected, prompt=none gets an
 * interaction_required error redirect instead of an HTML interstitial,
 * and the admin client form toggles the flag.
 */
final class UsernameAuthorizeGateIntegTest extends IntegTestCase
{
    public function testGatedClientBlocksUnclaimedThenClaimResumesToCode(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);

        $state = 'integ-gate-' . bin2hex(random_bytes(4));
        $authorize = $http->get($this->authorizePath(
            IntegFixtures::GATED_CLIENT_ID,
            IntegFixtures::GATED_REDIRECT_URI,
            $state,
        ));
        $this->assertSame(302, $authorize->getStatusCode(), (string) $authorize->getBody());
        $this->assertTrue(
            $http->isRedirectToPath($authorize, '/resources/profile/identity'),
            'Gated authorize must redirect to claim page; location=' . $authorize->getHeaderLine('Location'),
        );
        parse_str((string) parse_url($authorize->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('/oauth/authorize', $query['return'] ?? null);

        $claimPage = $http->get($authorize->getHeaderLine('Location'));
        $this->assertSame(200, $claimPage->getStatusCode(), (string) $claimPage->getBody());
        $this->assertSame(
            '/oauth/authorize',
            $http->parseHiddenField((string) $claimPage->getBody(), 'return_to'),
        );
        $csrf = $http->parseCsrfToken((string) $claimPage->getBody());
        $this->assertSame(2, substr_count((string) $claimPage->getBody(), 'name="return_to"'));

        // Saving primary home first must not drop the OAuth resume.
        $saveHome = $http->postForm('/resources/profile/primary-home', [
            '_csrf_token' => $csrf,
            'primary_host_id' => '',
            'primary_home_visibility' => 'private',
            'return_to' => '/oauth/authorize',
        ]);
        $this->assertTrue($http->isRedirectToPath($saveHome, '/resources/profile/identity'));
        parse_str((string) parse_url($saveHome->getHeaderLine('Location'), PHP_URL_QUERY), $saveQuery);
        $this->assertSame('/oauth/authorize', $saveQuery['return'] ?? null);
        $claimPage = $http->get($saveHome->getHeaderLine('Location'));
        $this->assertSame(200, $claimPage->getStatusCode(), (string) $claimPage->getBody());
        $this->assertSame('/oauth/authorize', $http->parseHiddenField((string) $claimPage->getBody(), 'return_to'));
        $csrf = $http->parseCsrfToken((string) $claimPage->getBody());

        $claim = $http->postForm('/resources/profile/username', [
            '_csrf_token' => $csrf,
            'username' => 'integ-gated-player',
            'return_to' => '/oauth/authorize',
        ]);
        $this->assertTrue(
            $http->isRedirectToPath($claim, '/oauth/authorize'),
            'Claim must resume authorize; location=' . $claim->getHeaderLine('Location'),
        );

        // Back-button/race: revisiting the claim page already claimed
        // offers a Continue link back into the stored authorize flow.
        $claimPageAfter = $http->get('/resources/profile/identity?return=' . urlencode('/oauth/authorize'));
        $this->assertSame(200, $claimPageAfter->getStatusCode(), (string) $claimPageAfter->getBody());
        $this->assertStringContainsString('integ-gated-player', (string) $claimPageAfter->getBody());
        $this->assertStringContainsString('href="/oauth/authorize"', (string) $claimPageAfter->getBody());
        $this->assertStringContainsString('Continue', (string) $claimPageAfter->getBody());

        $code = $this->approveAndCaptureCode($http, $state);
        $this->assertNotSame('', $code);
    }

    public function testGatedClientPassesClaimedUser(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);
        $this->claimUsername($http, 'integ-gated-player');

        $state = 'integ-gate-claimed-' . bin2hex(random_bytes(4));
        $authorize = $http->get($this->authorizePath(
            IntegFixtures::GATED_CLIENT_ID,
            IntegFixtures::GATED_REDIRECT_URI,
            $state,
        ));
        $this->assertFalse(
            $http->isRedirectToPath($authorize, '/resources/profile/identity'),
            'Claimed user must not hit the claim gate; location=' . $authorize->getHeaderLine('Location'),
        );

        $code = $this->approveAndCaptureCode($http, $state, $authorize);
        $this->assertNotSame('', $code);
    }

    public function testUnflaggedClientUnaffectedForUnclaimedUser(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);

        $state = 'integ-ungated-' . bin2hex(random_bytes(4));
        $authorize = $http->get($this->authorizePath(
            IntegFixtures::CONFIDENTIAL_CLIENT_ID,
            IntegFixtures::CONFIDENTIAL_REDIRECT_URI,
            $state,
        ));
        $this->assertFalse(
            $http->isRedirectToPath($authorize, '/resources/profile/identity'),
            'Unflagged client must not gate; location=' . $authorize->getHeaderLine('Location'),
        );

        $code = $this->approveAndCaptureCode($http, $state, $authorize);
        $this->assertNotSame('', $code);
    }

    public function testPromptNoneGatedUnclaimedGetsInteractionRequired(): void
    {
        $http = new IntegHttp($this->integBaseUrl());
        $this->login($http, IntegFixtures::PLAYER_EMAIL);

        $state = 'integ-gate-none-' . bin2hex(random_bytes(4));
        $authorize = $http->get($this->authorizePath(
            IntegFixtures::GATED_CLIENT_ID,
            IntegFixtures::GATED_REDIRECT_URI,
            $state,
            ['prompt' => 'none'],
        ));

        $this->assertSame(302, $authorize->getStatusCode(), (string) $authorize->getBody());
        $location = $authorize->getHeaderLine('Location');
        $this->assertStringStartsWith(IntegFixtures::GATED_REDIRECT_URI . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('interaction_required', $query['error'] ?? null);
        $this->assertSame($state, $query['state'] ?? null);
        $this->assertArrayNotHasKey('code', $query);

        // No HTML interstitial was served and the flow recovers: a fresh
        // interactive authorize hits the claim gate as usual.
        $retry = $http->get($this->authorizePath(
            IntegFixtures::GATED_CLIENT_ID,
            IntegFixtures::GATED_REDIRECT_URI,
            $state,
        ));
        $this->assertTrue(
            $http->isRedirectToPath($retry, '/resources/profile/identity'),
            'Interactive retry must reach claim gate; location=' . $retry->getHeaderLine('Location'),
        );
    }

    public function testAdminToggleCreatesAndClearsGate(): void
    {
        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);

        $list = $adminHttp->get('/management/clients');
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        $this->assertStringContainsString('name="requires_username_claim"', (string) $list->getBody());
        $this->assertStringContainsString('Requires Username Claim', (string) $list->getBody());
        $gated = $this->parseClientRecord((string) $list->getBody(), IntegFixtures::GATED_CLIENT_ID);
        $this->assertTrue($gated['requiresUsernameClaim'] ?? null);
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        // Create a gated client through the admin form.
        $create = $adminHttp->postForm('/management/clients', [
            '_csrf_token' => $csrf,
            'name' => 'Integration UI gated client',
            'client_id' => IntegFixtures::UI_CREATED_CLIENT_ID,
            'client_secret' => 'integ-from-ui-secret',
            'redirect_uri' => IntegFixtures::UI_CREATED_REDIRECT_URI,
            'is_confidential' => '1',
            'is_dev' => '1',
            'requires_username_claim' => '1',
        ]);
        $this->assertTrue($adminHttp->isRedirectToPath($create, '/management/clients'));

        $afterCreate = $adminHttp->get('/management/clients');
        $created = $this->parseClientRecord((string) $afterCreate->getBody(), IntegFixtures::UI_CREATED_CLIENT_ID);
        $this->assertTrue($created['requiresUsernameClaim'] ?? null);
        $clientDbId = (int) ($created['id'] ?? 0);
        $this->assertGreaterThan(0, $clientDbId);
        $csrf = $adminHttp->parseCsrfToken((string) $afterCreate->getBody());

        // Unclaimed player is gated on the newly flagged client.
        $playerHttp = new IntegHttp($this->integBaseUrl());
        $this->login($playerHttp, IntegFixtures::PLAYER_EMAIL);
        $state = 'integ-ui-gated-' . bin2hex(random_bytes(4));
        $authorize = $playerHttp->get($this->authorizePath(
            IntegFixtures::UI_CREATED_CLIENT_ID,
            IntegFixtures::UI_CREATED_REDIRECT_URI,
            $state,
        ));
        $this->assertTrue(
            $playerHttp->isRedirectToPath($authorize, '/resources/profile/identity'),
            'Admin-flagged client must gate; location=' . $authorize->getHeaderLine('Location'),
        );

        // Admin unchecks the flag; the same unclaimed player now passes.
        $update = $adminHttp->postForm('/management/clients/' . $clientDbId, [
            '_csrf_token' => $csrf,
            'name' => 'Integration UI gated client',
            'client_id' => IntegFixtures::UI_CREATED_CLIENT_ID,
            'client_secret' => 'integ-from-ui-secret',
            'redirect_uri' => IntegFixtures::UI_CREATED_REDIRECT_URI,
            'is_confidential' => '1',
            'is_dev' => '1',
        ]);
        $this->assertTrue($adminHttp->isRedirectToPath($update, '/management/clients'));

        $afterUpdate = $adminHttp->get('/management/clients');
        $updated = $this->parseClientRecord((string) $afterUpdate->getBody(), IntegFixtures::UI_CREATED_CLIENT_ID);
        $this->assertFalse($updated['requiresUsernameClaim'] ?? null);

        // The player's stored auth request resumes; gate no longer applies.
        $resumed = $playerHttp->get('/oauth/authorize');
        $this->assertFalse(
            $playerHttp->isRedirectToPath($resumed, '/resources/profile/identity'),
            'Cleared flag must stop gating; location=' . $resumed->getHeaderLine('Location'),
        );
        $code = $this->approveAndCaptureCode($playerHttp, $state, $resumed);
        $this->assertNotSame('', $code);
    }

    /** @param array<string, string> $extra */
    private function authorizePath(string $clientId, string $redirectUri, string $state, array $extra = []): string
    {
        return '/oauth/authorize?' . http_build_query(array_merge([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid',
            'state' => $state,
            'nonce' => 'integ-gate-nonce',
        ], $extra));
    }

    /**
     * From a resumed /oauth/authorize (or an authorize response already in
     * hand), walk approve if needed and return the authorization code,
     * asserting state round-trips.
     */
    private function approveAndCaptureCode(
        IntegHttp $http,
        string $state,
        ?\Psr\Http\Message\ResponseInterface $authorize = null,
    ): string {
        $authorize ??= $http->get('/oauth/authorize');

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

        $this->assertContains($authorize->getStatusCode(), [301, 302], (string) $authorize->getBody());
        $callbackLocation = $http->redirectLocation($authorize);
        $this->assertNotNull($callbackLocation);
        parse_str((string) parse_url($callbackLocation, PHP_URL_QUERY), $query);
        $this->assertSame($state, $query['state'] ?? null);
        $code = $query['code'] ?? null;
        $this->assertIsString($code);

        return $code;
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

    /**
     * @return array<string, mixed>
     */
    private function parseClientRecord(string $html, string $identifier): array
    {
        preg_match_all('/data-client="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $encoded) {
            $json = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5);
            /** @var array<string, mixed>|null $client */
            $client = json_decode($json, true);
            if (is_array($client) && ($client['identifier'] ?? '') === $identifier) {
                return $client;
            }
        }

        throw new \RuntimeException("Client {$identifier} not found in management HTML");
    }
}
