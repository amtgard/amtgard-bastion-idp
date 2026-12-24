<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Services\Host\HostConflict;
use DateTimeImmutable;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * Raw-SQL repository over hosts / host_registry_meta, following the
 * UsernameClaimRepository pattern. AARO's Database has no transaction
 * API, so a mutation is write-row-then-increment-serial-then-audit;
 * the serial UPDATE itself is atomic (serial = serial + 1), so the
 * published serial is monotonic even if concurrent mutations read
 * back the same value — M5 reads the serial fresh at publish time.
 */
final class HostRepository implements HostRepositoryInterface
{
    private const COLUMNS = 'id, domain, display_name, community, environment, status, '
        . 'status_reason, status_changed_at, join_policy, flarum_url, matrix_server_name, '
        . 'matrix_homeserver_url, mas_issuer, element_url, admin_contact, client_ids, '
        . 'signing_key_fingerprint, created_at, updated_at';

    /** @var list<string> */
    private const MUTABLE = [
        'display_name', 'community', 'status', 'status_reason', 'status_changed_at',
        'join_policy', 'flarum_url', 'matrix_server_name', 'matrix_homeserver_url',
        'mas_issuer', 'element_url', 'admin_contact', 'client_ids',
        'signing_key_fingerprint', 'updated_at',
    ];

    public function __construct(
        private readonly Database $database,
    ) {
    }

    #[\Override]
    public function listHosts(): array
    {
        return $this->fetchRows(
            'SELECT ' . self::COLUMNS . ' FROM hosts ORDER BY environment ASC, domain ASC',
            [],
        );
    }

    #[\Override]
    public function findById(int $id): ?array
    {
        $rows = $this->fetchRows(
            'SELECT ' . self::COLUMNS . ' FROM hosts WHERE id = :id LIMIT 1',
            ['id' => $id],
        );

        return $rows[0] ?? null;
    }

    #[\Override]
    public function findByDomain(string $domain): ?array
    {
        $rows = $this->fetchRows(
            'SELECT ' . self::COLUMNS . ' FROM hosts WHERE domain = :domain LIMIT 1',
            ['domain' => $domain],
        );

        return $rows[0] ?? null;
    }

    #[\Override]
    public function insertHost(array $row): void
    {
        try {
            $this->execute(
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
                $this->params($row, [
                    'domain', 'display_name', 'community', 'environment', 'status',
                    'status_reason', 'status_changed_at', 'join_policy', 'flarum_url',
                    'matrix_server_name', 'matrix_homeserver_url', 'mas_issuer',
                    'element_url', 'admin_contact', 'client_ids',
                    'signing_key_fingerprint', 'created_at', 'updated_at',
                ]),
            );
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate')) {
                throw new HostConflict('host domain conflict', 0, $e);
            }
            throw $e;
        }
    }

    #[\Override]
    public function updateHost(int $id, array $row): void
    {
        $assignments = [];
        foreach (self::MUTABLE as $column) {
            $assignments[] = $column . ' = NULLIF(:' . $column . ', \'\')';
        }
        // status/display_name/join_policy/updated_at are never empty here;
        // NULLIF keeps one uniform binding shape for nullable columns.
        $params = $this->params($row, self::MUTABLE);
        $params['id'] = $id;
        $this->execute(
            'UPDATE hosts SET ' . implode(', ', $assignments) . ' WHERE id = :id',
            $params,
        );
    }

    #[\Override]
    public function incrementSerial(string $updatedAt): int
    {
        $this->execute(
            'UPDATE host_registry_meta SET serial = serial + 1, updated_at = :updated_at WHERE id = 1',
            ['updated_at' => $updatedAt],
        );

        return $this->currentSerial();
    }

    #[\Override]
    public function currentSerial(): int
    {
        $rows = $this->fetchRows(
            'SELECT serial FROM host_registry_meta WHERE id = 1 LIMIT 1',
            [],
            ['serial'],
        );

        return isset($rows[0]['serial']) ? (int) $rows[0]['serial'] : 0;
    }

    #[\Override]
    public function audit(?string $actorUserId, string $action, string $subject, array $details): void
    {
        $this->execute(
            'INSERT INTO registry_audit_log (id, actor_user_id, action, subject, details, created_at) '
            . 'VALUES (:id, NULLIF(:actor_user_id, \'\'), :action, :subject, :details, :created_at)',
            [
                'id' => Uuid::uuid4()->toString(),
                'actor_user_id' => $actorUserId ?? '',
                'action' => $action,
                'subject' => $subject,
                'details' => (string) json_encode($details),
                'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * @param array<string, string|null> $row
     * @param list<string> $columns
     * @return array<string, string>
     */
    private function params(array $row, array $columns): array
    {
        $params = [];
        foreach ($columns as $column) {
            $params[$column] = (string) ($row[$column] ?? '');
        }

        return $params;
    }

    /**
     * @param array<string, string|int> $params
     * @param list<string>|null $fields
     * @return list<array<string, string|int|null>>
     */
    private function fetchRows(string $sql, array $params, ?array $fields = null): array
    {
        $recordSet = $this->execute($sql, $params);
        $rows = [];
        while ($recordSet->next()) {
            $rows[] = $this->rowToArray($recordSet, $fields);
        }

        return $rows;
    }

    /** @param array<string, string|int> $params */
    private function execute(string $sql, array $params): RecordSet
    {
        $this->database->clear();
        foreach ($params as $key => $value) {
            $this->database->__set($key, $value);
        }

        return $this->database->execute($sql);
    }

    /**
     * @param list<string>|null $fields
     * @return array<string, string|int|null>
     */
    private function rowToArray(RecordSet $recordSet, ?array $fields = null): array
    {
        $fields ??= array_map('trim', explode(',', self::COLUMNS));
        $row = [];
        foreach ($fields as $field) {
            $value = $recordSet->$field;
            $row[$field] = match (true) {
                $value === null, $value === '' => null,
                $field === 'id', $field === 'serial' => (int) $value,
                default => (string) $value,
            };
        }

        return $row;
    }
}
