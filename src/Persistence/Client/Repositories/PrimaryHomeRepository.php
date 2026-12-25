<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;

/**
 * Raw-SQL repository over the users primary-home columns, following the
 * HostRepository pattern. The LEFT JOIN reads the selected host's
 * current status in the same query, so claim resolution can omit a
 * suspended/removed host while the preference itself is retained.
 */
final class PrimaryHomeRepository implements PrimaryHomeRepositoryInterface
{
    /** @var list<string> */
    private const FIELDS = [
        'primary_host_id', 'primary_home_visibility',
        'host_id', 'domain', 'display_name', 'environment', 'status',
    ];

    public function __construct(
        private readonly Database $database,
    ) {
    }

    #[\Override]
    public function preferenceForUser(string $userUuid): ?array
    {
        $recordSet = $this->execute(
            'SELECT u.primary_host_id AS primary_host_id, '
            . 'u.primary_home_visibility AS primary_home_visibility, '
            . 'h.id AS host_id, h.domain AS domain, h.display_name AS display_name, '
            . 'h.environment AS environment, h.status AS status '
            . 'FROM users u LEFT JOIN hosts h ON h.id = u.primary_host_id '
            . 'WHERE u.user_id = :user_id LIMIT 1',
            ['user_id' => $userUuid],
        );
        if (!$recordSet->next()) {
            return null;
        }

        $row = [];
        foreach (self::FIELDS as $field) {
            $value = $recordSet->$field;
            $row[$field] = match (true) {
                $value === null, $value === '' => null,
                $field === 'primary_host_id', $field === 'host_id' => (int) $value,
                default => (string) $value,
            };
        }

        return $row;
    }

    #[\Override]
    public function updatePreference(string $userUuid, ?int $primaryHostId, string $visibility): void
    {
        $this->execute(
            'UPDATE users SET primary_host_id = NULLIF(:primary_host_id, \'\'), '
            . 'primary_home_visibility = :primary_home_visibility '
            . 'WHERE user_id = :user_id',
            [
                'primary_host_id' => $primaryHostId === null ? '' : (string) $primaryHostId,
                'primary_home_visibility' => $visibility,
                'user_id' => $userUuid,
            ],
        );
    }

    /** @param array<string, string> $params */
    private function execute(string $sql, array $params): RecordSet
    {
        $this->database->clear();
        foreach ($params as $key => $value) {
            $this->database->__set($key, $value);
        }

        return $this->database->execute($sql);
    }
}
