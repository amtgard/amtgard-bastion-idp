<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Persistence;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepository;
use PHPUnit\Framework\TestCase;

final class PrimaryHomeRepositoryTest extends TestCase
{
    /** @var list<array{sql: string, params: array<string, string|int>}> */
    private array $executions = [];
    /** @var array<string, string|int> */
    private array $pendingParams = [];
    private int $clears = 0;

    private function database(mixed $recordSets = null): Database
    {
        $queue = is_array($recordSets) ? $recordSets : [$recordSets];
        $database = $this->createMock(Database::class);
        $database->method('clear')->willReturnCallback(function (): void {
            $this->clears++;
            $this->pendingParams = [];
        });
        $database->method('__set')->willReturnCallback(function (string $key, string|int|bool $value): void {
            $this->pendingParams[$key] = $value;
        });
        $database->method('execute')->willReturnCallback(
            function (string $sql) use (&$queue): RecordSet {
                $this->executions[] = ['sql' => $sql, 'params' => $this->pendingParams];
                $next = array_shift($queue);

                return $next ?? $this->recordSet([]);
            },
        );

        return $database;
    }

    /** @param list<array<string, string|int|null>> $rows */
    private function recordSet(array $rows): RecordSet
    {
        $recordSet = $this->createMock(RecordSet::class);
        $index = -1;
        $recordSet->method('next')->willReturnCallback(function () use (&$index, $rows): bool {
            $index++;

            return $index < count($rows);
        });
        $recordSet->method('__get')->willReturnCallback(
            function (string $field) use (&$index, $rows): mixed {
                return $rows[$index][$field] ?? null;
            },
        );

        return $recordSet;
    }

    public function testPreferenceForUserJoinsHostAndCastsIds(): void
    {
        $repository = new PrimaryHomeRepository($this->database($this->recordSet([[
            'primary_host_id' => '7',
            'primary_home_visibility' => 'public',
            'host_id' => '7',
            'domain' => 'rhorho.example.org',
            'display_name' => 'Rhorho',
            'environment' => 'staging',
            'status' => 'active',
        ]])));

        $row = $repository->preferenceForUser('user-1');

        $this->assertSame([
            'primary_host_id' => 7,
            'primary_home_visibility' => 'public',
            'host_id' => 7,
            'domain' => 'rhorho.example.org',
            'display_name' => 'Rhorho',
            'environment' => 'staging',
            'status' => 'active',
        ], $row);
        $this->assertSame(
            'SELECT u.primary_host_id AS primary_host_id, '
            . 'u.primary_home_visibility AS primary_home_visibility, '
            . 'h.id AS host_id, h.domain AS domain, h.display_name AS display_name, '
            . 'h.environment AS environment, h.status AS status '
            . 'FROM users u LEFT JOIN hosts h ON h.id = u.primary_host_id '
            . 'WHERE u.user_id = :user_id LIMIT 1',
            $this->executions[0]['sql'],
        );
        $this->assertSame(1, $this->clears);
        $this->assertSame(['user_id' => 'user-1'], $this->executions[0]['params']);
    }

    public function testPreferenceForUserWithoutHostNullsJoinedFields(): void
    {
        $repository = new PrimaryHomeRepository($this->database($this->recordSet([[
            'primary_host_id' => null,
            'primary_home_visibility' => 'private',
            'host_id' => null,
            'domain' => '',
            'display_name' => null,
            'environment' => null,
            'status' => null,
        ]])));

        $row = $repository->preferenceForUser('user-1');

        $this->assertNotNull($row);
        $this->assertNull($row['primary_host_id']);
        $this->assertSame('private', $row['primary_home_visibility']);
        $this->assertNull($row['host_id']);
        $this->assertNull($row['domain']);
        $this->assertNull($row['status']);
    }

    public function testPreferenceForMissingUserReturnsNull(): void
    {
        $repository = new PrimaryHomeRepository($this->database($this->recordSet([])));

        $this->assertNull($repository->preferenceForUser('missing'));
    }

    public function testUpdatePreferenceBindsHostAndVisibility(): void
    {
        $repository = new PrimaryHomeRepository($this->database());

        $repository->updatePreference('user-1', 7, 'public');

        $this->assertSame(
            "UPDATE users SET primary_host_id = NULLIF(:primary_host_id, ''), "
            . 'primary_home_visibility = :primary_home_visibility '
            . 'WHERE user_id = :user_id',
            $this->executions[0]['sql'],
        );
        $this->assertSame(1, $this->clears);
        $this->assertSame([
            'primary_host_id' => '7',
            'primary_home_visibility' => 'public',
            'user_id' => 'user-1',
        ], $this->executions[0]['params']);
    }

    public function testUpdatePreferenceClearBindsEmptyHost(): void
    {
        $repository = new PrimaryHomeRepository($this->database());

        $repository->updatePreference('user-1', null, 'private');

        $this->assertSame([
            'primary_host_id' => '',
            'primary_home_visibility' => 'private',
            'user_id' => 'user-1',
        ], $this->executions[0]['params']);
    }
}
