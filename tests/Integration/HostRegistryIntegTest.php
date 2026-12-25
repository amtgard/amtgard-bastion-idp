<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegHttp;

/**
 * Identity registry M4: admin host CRUD, non-admin denied, serial
 * monotonic across mutations and unchanged on no-op update. Join
 * policy is declared by the host; the registry publishes, does not set.
 */
final class HostRegistryIntegTest extends IntegTestCase
{
    /** @param array<string, string> $overrides @return array<string, string> */
    private function hostForm(array $overrides = []): array
    {
        return array_merge([
            'domain' => 'rhorho-staging.example.org',
            'display_name' => 'Rhorho (staging)',
            'community' => 'national',
            'environment' => 'staging',
            'status' => 'pending',
            'status_reason' => 'seeded pending federation review',
            'join_policy' => 'approval',
            'flarum_url' => 'https://rhorho-staging.example.org',
            'matrix_server_name' => 'matrix-staging.example.org',
            'matrix_homeserver_url' => 'https://matrix-staging.example.org',
            'mas_issuer' => 'https://mas-staging.example.org',
            'element_url' => 'https://element-staging.example.org',
            'admin_contact' => 'admin@example.org',
            'client_ids' => 'rhorho_flarum_staging, rhorho_mas_staging',
            'signing_key_fingerprint' => '',
        ], $overrides);
    }

    public function testAdminCrudSerialMonotonicAndNonAdminDenied(): void
    {
        $playerHttp = new IntegHttp($this->integBaseUrl());
        $this->login($playerHttp, IntegFixtures::PLAYER_EMAIL);
        $denied = $playerHttp->get('/management/hosts');
        $this->assertTrue(
            $playerHttp->isRedirectToPath($denied, '/resources/profile'),
            'Non-admin must be denied management hosts; location=' . $denied->getHeaderLine('Location'),
        );

        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);

        $list = $adminHttp->get('/management/hosts');
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        $this->assertStringContainsString('Host Registry', (string) $list->getBody());
        $this->assertStringContainsString(
            'declared by host — registry publishes, does not set',
            (string) $list->getBody(),
        );
        $this->assertSame(0, $this->serialFrom((string) $list->getBody()));
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        // Create pending staging host: serial 0 -> 1.
        $create = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm(),
        ));
        $this->assertStringContainsString(
            'success=host_created',
            $create->getHeaderLine('Location'),
            'create failed: ' . $create->getHeaderLine('Location'),
        );
        $listAfterCreate = $adminHttp->get('/management/hosts');
        $this->assertStringContainsString('rhorho-staging.example.org', (string) $listAfterCreate->getBody());
        $this->assertStringContainsString('pending', (string) $listAfterCreate->getBody());
        $this->assertSame(1, $this->serialFrom((string) $listAfterCreate->getBody()));
        $hostId = $this->hostIdFrom((string) $listAfterCreate->getBody());
        $csrf = $adminHttp->parseCsrfToken((string) $listAfterCreate->getBody());

        // Duplicate domain rejected; serial unchanged.
        $dupe = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm(),
        ));
        $this->assertStringContainsString('error=domain_taken', $dupe->getHeaderLine('Location'));

        // Status transition without reason rejected; serial unchanged.
        $noReason = $adminHttp->postForm('/management/hosts/' . $hostId, array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm(['status' => 'active', 'status_reason' => '']),
        ));
        $this->assertStringContainsString(
            'error=status_reason_required',
            $noReason->getHeaderLine('Location'),
        );

        // Activate with reason + declared join policy change: serial 1 -> 2.
        $activate = $adminHttp->postForm('/management/hosts/' . $hostId, array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm([
                'status' => 'active',
                'status_reason' => 'federation review passed',
                'join_policy' => 'open',
            ]),
        ));
        $this->assertStringContainsString(
            'success=host_updated',
            $activate->getHeaderLine('Location'),
            'activate failed: ' . $activate->getHeaderLine('Location'),
        );
        $listActive = $adminHttp->get('/management/hosts');
        $this->assertStringContainsString('active', (string) $listActive->getBody());
        $this->assertStringContainsString('join: open (declared by host)', (string) $listActive->getBody());
        $this->assertSame(2, $this->serialFrom((string) $listActive->getBody()));
        $csrf = $adminHttp->parseCsrfToken((string) $listActive->getBody());

        // No-op update: serial stays 2 (seed idempotency over HTTP).
        $noop = $adminHttp->postForm('/management/hosts/' . $hostId, array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm([
                'status' => 'active',
                'status_reason' => 'federation review passed',
                'join_policy' => 'open',
            ]),
        ));
        $this->assertStringContainsString('success=host_unchanged', $noop->getHeaderLine('Location'));
        $listNoop = $adminHttp->get('/management/hosts');
        $this->assertSame(2, $this->serialFrom((string) $listNoop->getBody()));
        $csrf = $adminHttp->parseCsrfToken((string) $listNoop->getBody());

        // Second host (active staging swordknight): serial 2 -> 3.
        $second = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm([
                'domain' => 'swordknight-staging.example.org',
                'display_name' => 'SwordKnight (staging)',
                'status' => 'active',
                'status_reason' => 'seeded active by operator',
                'flarum_url' => 'https://swordknight-staging.example.org',
                'matrix_server_name' => '',
                'matrix_homeserver_url' => '',
                'mas_issuer' => '',
                'element_url' => '',
                'client_ids' => '',
            ]),
        ));
        $this->assertStringContainsString('success=host_created', $second->getHeaderLine('Location'));
        $listFinal = $adminHttp->get('/management/hosts');
        $this->assertStringContainsString('swordknight-staging.example.org', (string) $listFinal->getBody());
        $this->assertSame(3, $this->serialFrom((string) $listFinal->getBody()));
    }

    public function testInvalidHostRejectedOverHttp(): void
    {
        $adminHttp = new IntegHttp($this->integBaseUrl());
        $this->login($adminHttp, IntegFixtures::ADMIN_EMAIL);
        $list = $adminHttp->get('/management/hosts');
        $csrf = $adminHttp->parseCsrfToken((string) $list->getBody());

        $bad = $adminHttp->postForm('/management/hosts', array_merge(
            ['_csrf_token' => $csrf],
            $this->hostForm(['domain' => 'https://not-a-domain.example.org']),
        ));
        $this->assertStringContainsString('error=invalid_domain', $bad->getHeaderLine('Location'));

        $listAfter = $adminHttp->get('/management/hosts');
        $this->assertSame(0, $this->serialFrom((string) $listAfter->getBody()));
    }

    private function serialFrom(string $body): int
    {
        $this->assertMatchesRegularExpression('/Registry serial: <strong>(\d+)<\/strong>/', $body);
        preg_match('/Registry serial: <strong>(\d+)<\/strong>/', $body, $matches);

        return (int) $matches[1];
    }

    private function hostIdFrom(string $body): int
    {
        $this->assertMatchesRegularExpression('#action="/management/hosts/(\d+)"#', $body);
        preg_match('#action="/management/hosts/(\d+)"#', $body, $matches);

        return (int) $matches[1];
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
}
