<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use Amtgard\IdP\Tests\Integration\Support\IntegDb;
use Amtgard\IdP\Tests\Integration\Support\IntegHttp;
use PDO;

/**
 * Denormalized user_search_index: triggers keep it consistent with
 * users / username_claims / hosts, and the relying-party search API
 * partial-matches username/name/email without ever returning email.
 */
final class UserSearchIndexIntegTest extends IntegTestCase
{
    private IntegHttp $http;
    private PDO $pdo;
    private string $playerUuid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new IntegHttp($this->integBaseUrl());
        $this->pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                (string) (getenv('DB_HOST') ?: '127.0.0.1'),
                (string) (getenv('DB_PORT') ?: '36307'),
                (string) (getenv('DB_NAME') ?: 'idp'),
            ),
            (string) (getenv('DB_USER') ?: 'idp'),
            (string) (getenv('DB_PASS') ?: 'secret'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->playerUuid = IntegDb::idpUserUuidForEmail(IntegFixtures::PLAYER_EMAIL);
    }

    /** @return array<string, string|null>|null */
    private function indexRow(): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT search_key, username, name, email, primary_home '
            . 'FROM user_search_index WHERE search_key = ?',
        );
        $stmt->execute([$this->playerUuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array{status: int, body: string, usernames: list<array<string, mixed>>} */
    private function search(string $q, bool $auth = true): array
    {
        $path = '/resources/client/usernames/search?q=' . rawurlencode($q);
        $response = $auth
            ? $this->http->getWithBasicAuth(
                $path,
                IntegFixtures::NO_IAM_CLIENT_ID,
                IntegFixtures::NO_IAM_CLIENT_SECRET,
            )
            : $this->http->get($path);
        $payload = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getBody(),
            'usernames' => is_array($payload['usernames'] ?? null)
                ? $payload['usernames'] : [],
        ];
    }

    public function testIndexTriggersAndPartialSearchWithoutEmailLeak(): void
    {
        // Backfill/seed state: player exists in the index, unclaimed.
        $row = $this->indexRow();
        $this->assertNotNull($row, 'index row backfilled/trigger-created');
        $this->assertNull($row['username']);
        $this->assertSame(IntegFixtures::PLAYER_EMAIL, $row['email']);

        // Claim + primary home (legacy visibility='private' row:
        // always public when set) flow into the index by trigger.
        $this->pdo->prepare(
            "INSERT INTO hosts (domain, display_name, environment, status, created_at, updated_at)
             VALUES ('search-test.example', 'Search Test', 'staging', 'active', NOW(), NOW())",
        )->execute();
        $hostId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            "INSERT INTO username_claims
                (username, user_id, former_user_id, status, source, note, claimed_at, updated_at)
             VALUES ('searchy', ?, NULL, 'claimed', 'self', NULL, NOW(), NOW())",
        )->execute([$this->playerUuid]);
        $this->pdo->prepare(
            "UPDATE users SET first_name = 'Searchy', last_name = 'McTestface',
                primary_host_id = ?, primary_home_visibility = 'private'
             WHERE user_id = ?",
        )->execute([$hostId, $this->playerUuid]);

        $row = $this->indexRow();
        $this->assertSame('searchy', $row['username'] ?? null);
        $this->assertSame('Searchy McTestface', $row['name'] ?? null);
        $this->assertSame('search-test.example', $row['primary_home'] ?? null);

        // Partial search by username, name word, and email prefix.
        foreach (['sear', 'mctest', 'integ-player@exa'] as $q) {
            $result = $this->search($q);
            $this->assertSame(200, $result['status'], $result['body']);
            $this->assertSame('searchy', $result['usernames'][0]['username'] ?? null, $q);
            $this->assertSame('search-test.example', $result['usernames'][0]['primary_host'] ?? null);
            $this->assertStringNotContainsString(
                IntegFixtures::PLAYER_EMAIL, $result['body'], 'email never returned');
            $this->assertArrayNotHasKey('email', $result['usernames'][0]);
        }

        // Flipping the deprecated visibility column either way
        // never hides the primary home (always public when set).
        foreach (['public', 'private'] as $visibility) {
            $this->pdo->prepare(
                'UPDATE users SET primary_home_visibility = ? WHERE user_id = ?',
            )->execute([$visibility, $this->playerUuid]);
            $this->assertSame(
                'search-test.example',
                $this->indexRow()['primary_home'] ?? null,
                "visibility={$visibility} must not gate primary_home",
            );
            $this->assertSame(
                'search-test.example',
                $this->search('sear')['usernames'][0]['primary_host'] ?? null,
            );
        }

        // Host suspension clears it; reactivation restores.
        $this->pdo->prepare("UPDATE hosts SET status = 'suspended' WHERE id = ?")
            ->execute([$hostId]);
        $this->assertNull($this->indexRow()['primary_home'] ?? null);
        $this->pdo->prepare("UPDATE hosts SET status = 'active' WHERE id = ?")
            ->execute([$hostId]);
        $this->assertSame('search-test.example', $this->indexRow()['primary_home'] ?? null);

        // Tombstoning the claim removes the username from search.
        $this->pdo->prepare(
            "UPDATE username_claims SET status = 'tombstoned',
                former_user_id = user_id, user_id = NULL
             WHERE username = 'searchy'",
        )->execute();
        $this->assertNull($this->indexRow()['username'] ?? null);
        $this->assertSame([], $this->search('sear')['usernames']);

        // Auth + validation gates.
        $this->assertSame(401, $this->search('sear', false)['status']);
        $this->assertSame(400, $this->search('s')['status']);
    }
}
