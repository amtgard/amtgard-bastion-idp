<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Persistence;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepository;
use Amtgard\IdP\Services\Host\HostConflict;
use PDOException;
use PHPUnit\Framework\TestCase;

final class HostRepositoryTest extends TestCase
{
    /** @var list<array{sql: string, params: array<string, string|int>}> */
    private array $executions = [];
    /** @var array<string, string|int> */
    private array $pendingParams = [];

    private function database(mixed $recordSets = null, ?PDOException $failure = null): Database
    {
        $queue = is_array($recordSets) ? $recordSets : [$recordSets];
        $database = $this->createMock(Database::class);
        $database->method('clear')->willReturnCallback(function (): void {
            $this->pendingParams = [];
        });
        $database->method('__set')->willReturnCallback(function (string $key, string|int|bool $value): void {
            $this->pendingParams[$key] = $value;
        });
        $database->method('execute')->willReturnCallback(
            function (string $sql) use (&$queue, $failure): RecordSet {
                $this->executions[] = ['sql' => $sql, 'params' => $this->pendingParams];
                if ($failure !== null) {
                    throw $failure;
                }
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

    /** @return array<string, string|int|null> */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'id' => '7',
            'domain' => 'rhorho-staging.example.org',
            'display_name' => 'Rhorho (staging)',
            'community' => null,
            'environment' => 'staging',
            'status' => 'pending',
            'status_reason' => 'seeded',
            'status_changed_at' => '2026-12-24 00:00:00',
            'join_policy' => 'approval',
            'flarum_url' => null,
            'matrix_server_name' => null,
            'matrix_homeserver_url' => null,
            'mas_issuer' => null,
            'element_url' => null,
            'admin_contact' => 'admin@example.org',
            'client_ids' => '["a_client"]',
            'signing_key_fingerprint' => null,
            'created_at' => '2026-12-24 00:00:00',
            'updated_at' => '2026-12-24 00:00:00',
        ], $overrides);
    }

    public function testFindersAndListCastIdAndNulls(): void
    {
        $repo = new HostRepository($this->database($this->recordSet([$this->row()])));
        $found = $repo->findByDomain('rhorho-staging.example.org');
        $this->assertSame(7, $found['id']);
        $this->assertNull($found['community']);
        $this->assertSame(
            'SELECT id, domain, display_name, community, environment, status, status_reason, status_changed_at, join_policy, flarum_url, matrix_server_name, matrix_homeserver_url, mas_issuer, element_url, admin_contact, client_ids, signing_key_fingerprint, created_at, updated_at FROM hosts WHERE domain = :domain LIMIT 1',
            $this->executions[0]['sql'],
        );
        $this->assertSame(['domain' => 'rhorho-staging.example.org'], $this->executions[0]['params']);

        $this->executions = [];
        $repo = new HostRepository($this->database($this->recordSet([])));
        $this->assertNull($repo->findById(99));
        $this->assertSame(
            'SELECT id, domain, display_name, community, environment, status, status_reason, status_changed_at, join_policy, flarum_url, matrix_server_name, matrix_homeserver_url, mas_issuer, element_url, admin_contact, client_ids, signing_key_fingerprint, created_at, updated_at FROM hosts WHERE id = :id LIMIT 1',
            $this->executions[0]['sql'],
        );
        $this->assertSame(['id' => 99], $this->executions[0]['params']);

        $this->executions = [];
        $repo = new HostRepository($this->database($this->recordSet([$this->row()])));
        $this->assertCount(1, $repo->listHosts());
        $this->assertSame(
            'SELECT id, domain, display_name, community, environment, status, status_reason, status_changed_at, join_policy, flarum_url, matrix_server_name, matrix_homeserver_url, mas_issuer, element_url, admin_contact, client_ids, signing_key_fingerprint, created_at, updated_at FROM hosts ORDER BY environment ASC, domain ASC',
            $this->executions[0]['sql'],
        );
    }

    public function testInsertUpdateSerialAndAudit(): void
    {
        $repo = new HostRepository($this->database([
            $this->recordSet([]),
            $this->recordSet([]),
            $this->recordSet([]),
            $this->recordSet([['serial' => '3']]),
            $this->recordSet([['serial' => '3']]),
            $this->recordSet([]),
        ]));
        $row = $this->row();
        unset($row['id']);
        $repo->insertHost(array_map(
            static fn (mixed $v): ?string => $v === null ? null : (string) $v,
            $row,
        ));
        $this->assertSame(
            'INSERT INTO hosts (domain, display_name, community, environment, status, '
            . 'status_reason, status_changed_at, join_policy, flarum_url, matrix_server_name, '
            . 'matrix_homeserver_url, mas_issuer, element_url, admin_contact, client_ids, '
            . 'signing_key_fingerprint, created_at, updated_at) VALUES ('
            . ':domain, :display_name, NULLIF(:community, \'\'), :environment, :status, '
            . 'NULLIF(:status_reason, \'\'), NULLIF(:status_changed_at, \'\'), :join_policy, '
            . 'NULLIF(:flarum_url, \'\'), NULLIF(:matrix_server_name, \'\'), '
            . 'NULLIF(:matrix_homeserver_url, \'\'), NULLIF(:mas_issuer, \'\'), '
            . 'NULLIF(:element_url, \'\'), NULLIF(:admin_contact, \'\'), '
            . 'NULLIF(:client_ids, \'\'), NULLIF(:signing_key_fingerprint, \'\'), '
            . ':created_at, :updated_at)',
            $this->executions[0]['sql'],
        );
        $this->assertSame('', $this->executions[0]['params']['community']);

        $repo->updateHost(7, ['display_name' => 'Renamed', 'updated_at' => '2026-12-24 01:00:00']);
        $this->assertSame(
            'UPDATE hosts SET display_name = NULLIF(:display_name, \'\'), '
            . 'community = NULLIF(:community, \'\'), status = NULLIF(:status, \'\'), '
            . 'status_reason = NULLIF(:status_reason, \'\'), '
            . 'status_changed_at = NULLIF(:status_changed_at, \'\'), '
            . 'join_policy = NULLIF(:join_policy, \'\'), flarum_url = NULLIF(:flarum_url, \'\'), '
            . 'matrix_server_name = NULLIF(:matrix_server_name, \'\'), '
            . 'matrix_homeserver_url = NULLIF(:matrix_homeserver_url, \'\'), '
            . 'mas_issuer = NULLIF(:mas_issuer, \'\'), element_url = NULLIF(:element_url, \'\'), '
            . 'admin_contact = NULLIF(:admin_contact, \'\'), client_ids = NULLIF(:client_ids, \'\'), '
            . 'signing_key_fingerprint = NULLIF(:signing_key_fingerprint, \'\'), '
            . 'updated_at = NULLIF(:updated_at, \'\') WHERE id = :id',
            $this->executions[1]['sql'],
        );
        $this->assertSame(7, $this->executions[1]['params']['id']);
        $this->assertSame('Renamed', $this->executions[1]['params']['display_name']);

        $this->assertSame(3, $repo->incrementSerial('2026-12-24 01:00:00'));
        $this->assertSame(
            'UPDATE host_registry_meta SET serial = serial + 1, updated_at = :updated_at WHERE id = 1',
            $this->executions[2]['sql'],
        );
        $this->assertSame(
            'SELECT serial FROM host_registry_meta WHERE id = 1 LIMIT 1',
            $this->executions[3]['sql'],
        );
        $this->assertSame(3, $repo->currentSerial());

        $repo->audit(null, 'host_created', 'rhorho-staging.example.org', ['serial' => 3]);
        $audit = $this->executions[5];
        $this->assertSame(
            'INSERT INTO registry_audit_log (id, actor_user_id, action, subject, details, created_at) '
            . 'VALUES (:id, NULLIF(:actor_user_id, \'\'), :action, :subject, :details, :created_at)',
            $audit['sql'],
        );
        $this->assertSame('', $audit['params']['actor_user_id']);
        $this->assertSame('{"serial":3}', $audit['params']['details']);
    }

    public function testCurrentSerialDefaultsZeroWhenMetaMissing(): void
    {
        $repo = new HostRepository($this->database($this->recordSet([])));
        $this->assertSame(0, $repo->currentSerial());
    }

    public function testInsertDuplicateBecomesHostConflictAndOtherErrorsRethrow(): void
    {
        $duplicate = new PDOException("Duplicate entry 'x' for key 'ux_hosts_domain'", 23000);
        $repo = new HostRepository($this->database(null, $duplicate));
        try {
            $repo->insertHost(['domain' => 'x.example.org']);
            $this->fail('expected HostConflict');
        } catch (HostConflict) {
            $this->addToAssertionCount(1);
        }

        $other = new PDOException('connection lost', 2006);
        $repo = new HostRepository($this->database(null, $other));
        $this->expectException(PDOException::class);
        $repo->insertHost(['domain' => 'x.example.org']);
    }
}
