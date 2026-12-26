<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Persistence;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\UsernameClaimRepository;
use Amtgard\IdP\Services\Username\UsernameClaimConflict;
use PDOException;
use PHPUnit\Framework\TestCase;

final class UsernameClaimRepositoryTest extends TestCase
{
    /** @var list<array{sql: string, params: array<string, string|int>}> */
    private array $executions = [];
    /** @var array<string, string|int> */
    private array $pendingParams = [];

    private function database(?RecordSet $recordSet = null, ?PDOException $failure = null): Database
    {
        $database = $this->createMock(Database::class);
        $database->method('clear')->willReturnCallback(function (): void {
            $this->pendingParams = [];
        });
        $database->method('__set')->willReturnCallback(function (string $key, string|int|bool $value): void {
            $this->pendingParams[$key] = $value;
        });
        $database->method('execute')->willReturnCallback(
            function (string $sql) use ($recordSet, $failure): RecordSet {
                $this->executions[] = ['sql' => $sql, 'params' => $this->pendingParams];
                if ($failure !== null) {
                    throw $failure;
                }

                return $recordSet ?? $this->recordSet([]);
            },
        );

        return $database;
    }

    /** @param list<array<string, string|null>> $rows */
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

    /** @return array<string, string|null> */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'username' => 'ada',
            'user_id' => 'user-1',
            'former_user_id' => null,
            'status' => 'claimed',
            'source' => 'self',
            'note' => null,
            'claimed_at' => '2026-12-24 00:00:00',
            'updated_at' => '2026-12-24 00:00:00',
        ], $overrides);
    }

    public function testFindByUsernameAndClaimedByUserId(): void
    {
        $repo = new UsernameClaimRepository($this->database($this->recordSet([$this->row()])));
        $this->assertSame($this->row(), $repo->findByUsername('ada'));
        $this->assertSame('SELECT username, user_id, former_user_id, status, source, note, claimed_at, updated_at FROM username_claims WHERE username = :username LIMIT 1', $this->executions[0]['sql']);
        $this->assertSame(['username' => 'ada'], $this->executions[0]['params']);

        $this->executions = [];
        $repo = new UsernameClaimRepository($this->database($this->recordSet([])));
        $this->assertNull($repo->findClaimedByUserId('user-1'));
        $this->assertSame("SELECT username, user_id, former_user_id, status, source, note, claimed_at, updated_at FROM username_claims WHERE user_id = :user_id AND status = 'claimed' LIMIT 1", $this->executions[0]['sql']);
        $this->assertSame(['user_id' => 'user-1'], $this->executions[0]['params']);
    }

    public function testRowHydrationNullsEmptyStrings(): void
    {
        $repo = new UsernameClaimRepository($this->database($this->recordSet([
            $this->row(['user_id' => '', 'former_user_id' => 'former-1', 'note' => 'why', 'status' => 'tombstoned']),
        ])));
        $row = $repo->findByUsername('ada');
        $this->assertNull($row['user_id']);
        $this->assertSame('former-1', $row['former_user_id']);
        $this->assertSame('why', $row['note']);
    }

    public function testInsertClaimBindsNullablesAsEmptyForNullif(): void
    {
        $repo = new UsernameClaimRepository($this->database());
        $repo->insertClaim($this->row(['user_id' => null, 'status' => 'reserved', 'source' => 'seed']));

        $this->assertSame(
            "INSERT INTO username_claims (username, user_id, former_user_id, status, source, note, claimed_at, updated_at) VALUES (:username, NULLIF(:user_id, ''), "
            . "NULLIF(:former_user_id, ''), :status, :source, NULLIF(:note, ''), :claimed_at, :updated_at)",
            $this->executions[0]['sql'],
        );
        $this->assertSame('', $this->executions[0]['params']['user_id']);
        $this->assertSame('reserved', $this->executions[0]['params']['status']);
    }

    public function testInsertClaimDuplicateBecomesConflict(): void
    {
        $repo = new UsernameClaimRepository($this->database(
            failure: new PDOException("SQLSTATE[23000]: Duplicate entry 'ada' for key 'PRIMARY'"),
        ));
        $this->expectException(UsernameClaimConflict::class);
        $repo->insertClaim($this->row());
    }

    public function testInsertClaimDuplicateMessageWithoutSqlstateBecomesConflict(): void
    {
        $repo = new UsernameClaimRepository($this->database(
            failure: new PDOException('Duplicate entry'),
        ));
        $this->expectException(UsernameClaimConflict::class);
        $repo->insertClaim($this->row());
    }

    public function testInsertClaimOtherPdoErrorRethrows(): void
    {
        $repo = new UsernameClaimRepository($this->database(
            failure: new PDOException('connection lost'),
        ));
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('connection lost');
        $repo->insertClaim($this->row());
    }

    public function testDeleteTombstoneRestoreAndMirrorSql(): void
    {
        $repo = new UsernameClaimRepository($this->database());
        $repo->deleteClaim('ada');
        $repo->tombstoneClaim('ada', 'reason', '2026-12-24 01:00:00');
        $repo->restoreClaim('ada', 'user-1', '2026-12-24 02:00:00');
        $repo->updateMirror('user-1', 'ada-lovelace');

        $this->assertSame('DELETE FROM username_claims WHERE username = :username', $this->executions[0]['sql']);
        $this->assertSame(
            "UPDATE username_claims SET status = 'tombstoned', former_user_id = user_id, user_id = NULL, "
            . "note = :note, updated_at = :updated_at WHERE username = :username AND status = 'claimed' AND user_id IS NOT NULL",
            $this->executions[1]['sql'],
        );
        $this->assertSame('reason', $this->executions[1]['params']['note']);
        $this->assertSame(
            "UPDATE username_claims SET status = 'claimed', user_id = :user_id, former_user_id = NULL, "
            . "updated_at = :updated_at WHERE username = :username AND status = 'tombstoned' AND former_user_id = :user_id",
            $this->executions[2]['sql'],
        );
        $this->assertSame('UPDATE users SET username = :username WHERE user_id = :user_id', $this->executions[3]['sql']);
        $this->assertSame(
            ['username' => 'ada-lovelace', 'user_id' => 'user-1'],
            $this->executions[3]['params'],
        );
    }

    public function testSearchEscapesLikeWildcards(): void
    {
        $repo = new UsernameClaimRepository($this->database($this->recordSet([$this->row()])));
        $rows = $repo->searchClaims('a_%\\', 10);

        $this->assertCount(1, $rows);
        $this->assertSame('%a\\_\\%\\\\%', $this->executions[0]['params']['pattern']);
        $this->assertSame(10, $this->executions[0]['params']['limit']);
        $this->assertSame(
            "SELECT username, user_id, former_user_id, status, source, note, claimed_at, updated_at FROM username_claims WHERE username LIKE :pattern ESCAPE '\\\\' "
            . 'ORDER BY username ASC LIMIT :limit',
            $this->executions[0]['sql'],
        );
    }

    public function testAuditInsertsJsonDetailsWithUuid(): void
    {
        $repo = new UsernameClaimRepository($this->database());
        $repo->audit('admin-1', 'username_reserved', 'polaris', ['note' => 'kingdom']);
        $repo->audit(null, 'username_claimed', 'ada', ['source' => 'legacy']);

        $this->assertSame(
            "INSERT INTO registry_audit_log (id, actor_user_id, action, subject, details, created_at) "
            . "VALUES (:id, NULLIF(:actor_user_id, ''), :action, :subject, :details, :created_at)",
            $this->executions[0]['sql'],
        );
        $params = $this->executions[0]['params'];
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            (string) $params['id'],
        );
        $this->assertSame('admin-1', $params['actor_user_id']);
        $this->assertSame('{"note":"kingdom"}', $params['details']);
        $this->assertSame('', $this->executions[1]['params']['actor_user_id']);
    }

    public function testSearchIndexByPrefixSqlAndHydration(): void
    {
        $repo = new UsernameClaimRepository($this->database($this->recordSet([
            ['username' => 'megiddo', 'name' => 'Noah S', 'primary_host' => 'staging.rhorho.net'],
            ['username' => 'megatron', 'name' => '', 'primary_host' => ''],
        ])));
        $rows = $repo->searchIndexByPrefix('meg_%', 10);

        $this->assertSame([
            ['username' => 'megiddo', 'name' => 'Noah S', 'primary_host' => 'staging.rhorho.net'],
            ['username' => 'megatron', 'name' => null, 'primary_host' => null],
        ], $rows);
        $sql = $this->executions[0]['sql'];
        $this->assertStringContainsString('FROM user_search_index', $sql);
        $this->assertStringContainsString('username IS NOT NULL', $sql);
        // Email is a search key only: matched in WHERE, never selected.
        $this->assertStringContainsString('email LIKE', $sql);
        $this->assertStringNotContainsString('SELECT username, name, email', $sql);
        $this->assertSame('meg\\_\\%%', $this->executions[0]['params']['pattern_username']);
        $this->assertSame('% meg\\_\\%%', $this->executions[0]['params']['word_pattern']);
        $this->assertSame(10, $this->executions[0]['params']['limit']);
    }
}
