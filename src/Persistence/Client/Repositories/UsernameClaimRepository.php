<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\ActiveRecordOrm\RecordSet;
use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Services\Username\UsernameClaimConflict;
use DateTimeImmutable;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * Raw-SQL repository over username_claims / registry_audit_log, following
 * the OrkClaimPendingRepository pattern. AARO's Database has no transaction
 * API (verified against active-record-orm 1.7: __set/execute/clear only),
 * so atomicity is the insert-first + compensating-action design in
 * UsernameRegistry (identity registry design §3.1).
 */
final class UsernameClaimRepository implements UsernameClaimRepositoryInterface
{
    private const COLUMNS = 'username, user_id, former_user_id, status, source, note, claimed_at, updated_at';

    public function __construct(
        private readonly Database $database,
    ) {
    }

    #[\Override]
    public function findByUsername(string $username): ?array
    {
        $rows = $this->fetchRows(
            'SELECT ' . self::COLUMNS . ' FROM username_claims WHERE username = :username LIMIT 1',
            ['username' => $username],
        );

        return $rows[0] ?? null;
    }

    #[\Override]
    public function findClaimedByUserId(string $userId): ?array
    {
        $rows = $this->fetchRows(
            'SELECT ' . self::COLUMNS . " FROM username_claims WHERE user_id = :user_id AND status = 'claimed' LIMIT 1",
            ['user_id' => $userId],
        );

        return $rows[0] ?? null;
    }

    #[\Override]
    public function insertClaim(array $row): void
    {
        try {
            $this->execute(
                'INSERT INTO username_claims (' . self::COLUMNS . ') VALUES ('
                . ':username, NULLIF(:user_id, \'\'), NULLIF(:former_user_id, \'\'), '
                . ':status, :source, NULLIF(:note, \'\'), :claimed_at, :updated_at)',
                [
                    'username' => (string) $row['username'],
                    'user_id' => (string) ($row['user_id'] ?? ''),
                    'former_user_id' => (string) ($row['former_user_id'] ?? ''),
                    'status' => (string) $row['status'],
                    'source' => (string) $row['source'],
                    'note' => (string) ($row['note'] ?? ''),
                    'claimed_at' => (string) $row['claimed_at'],
                    'updated_at' => (string) $row['updated_at'],
                ],
            );
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate')) {
                throw new UsernameClaimConflict('username claim conflict', 0, $e);
            }
            throw $e;
        }
    }

    #[\Override]
    public function deleteClaim(string $username): void
    {
        $this->execute(
            'DELETE FROM username_claims WHERE username = :username',
            ['username' => $username],
        );
    }

    #[\Override]
    public function deleteClaimIfOwned(string $username, ?string $userId, string $status): void
    {
        if ($userId === null) {
            $this->execute(
                'DELETE FROM username_claims WHERE username = :username '
                . 'AND user_id IS NULL AND status = :status',
                ['username' => $username, 'status' => $status],
            );
        } else {
            $this->execute(
                'DELETE FROM username_claims WHERE username = :username '
                . 'AND user_id = :user_id AND status = :status',
                ['username' => $username, 'user_id' => $userId, 'status' => $status],
            );
        }
    }

    #[\Override]
    public function tombstoneClaim(string $username, string $note, string $updatedAt): void
    {
        $this->execute(
            "UPDATE username_claims SET status = 'tombstoned', former_user_id = user_id, user_id = NULL, "
            . 'note = :note, updated_at = :updated_at '
            . "WHERE username = :username AND status = 'claimed' AND user_id IS NOT NULL",
            ['username' => $username, 'note' => $note, 'updated_at' => $updatedAt],
        );
    }

    #[\Override]
    public function restoreClaim(string $username, string $userId, string $updatedAt): void
    {
        $this->execute(
            "UPDATE username_claims SET status = 'claimed', user_id = :user_id, former_user_id = NULL, "
            . 'updated_at = :updated_at '
            . "WHERE username = :username AND status = 'tombstoned' AND former_user_id = :user_id",
            ['username' => $username, 'user_id' => $userId, 'updated_at' => $updatedAt],
        );
    }

    #[\Override]
    public function updateMirror(string $userId, string $username): void
    {
        $this->execute(
            'UPDATE users SET username = :username WHERE user_id = :user_id',
            ['username' => $username, 'user_id' => $userId],
        );
    }

    #[\Override]
    public function mirrorUsername(string $userId): ?string
    {
        $rows = $this->fetchRows(
            'SELECT username FROM users WHERE user_id = :user_id LIMIT 1',
            ['user_id' => $userId],
            ['username'],
        );

        return isset($rows[0]['username']) ? (string) $rows[0]['username'] : null;
    }

    #[\Override]
    public function searchClaims(string $query, int $limit): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);

        return $this->fetchRows(
            'SELECT ' . self::COLUMNS . ' FROM username_claims '
            . "WHERE username LIKE :pattern ESCAPE '\\\\' ORDER BY username ASC LIMIT :limit",
            ['pattern' => '%' . $escaped . '%', 'limit' => $limit],
        );
    }

    #[\Override]
    public function searchIndexByPrefix(string $prefix, int $limit): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
        // Backed by user_search_index (denormalized, trigger-kept):
        // prefix match on username / name / name-word / email.
        // Email is matched but never selected.
        $recordSet = $this->execute(
            'SELECT username, name, primary_home AS primary_host '
            . 'FROM user_search_index '
            . 'WHERE username IS NOT NULL AND ('
            . "username LIKE :pattern_username ESCAPE '\\\\' "
            . "OR name LIKE :pattern_name ESCAPE '\\\\' "
            . "OR name LIKE :word_pattern ESCAPE '\\\\' "
            . "OR email LIKE :pattern_email ESCAPE '\\\\') "
            . 'ORDER BY (username = :exact) DESC, '
            . "username LIKE :pattern_order ESCAPE '\\\\' DESC, username ASC "
            . 'LIMIT :limit',
            [
                'pattern_username' => $escaped . '%',
                'pattern_name' => $escaped . '%',
                'word_pattern' => '% ' . $escaped . '%',
                'pattern_email' => $escaped . '%',
                'exact' => $prefix,
                'pattern_order' => $escaped . '%',
                'limit' => $limit,
            ],
        );
        $rows = [];
        while ($recordSet->next()) {
            $rows[] = [
                'username' => (string) $recordSet->username,
                'name' => self::nullableString($recordSet->name),
                'primary_host' => self::nullableString($recordSet->primary_host),
            ];
        }

        return $rows;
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
     * @param array<string, string|int> $params
     * @return list<array<string, string|null>>
     */
    private function fetchRows(string $sql, array $params): array
    {
        $recordSet = $this->execute($sql, $params);
        $rows = [];
        while ($recordSet->next()) {
            $rows[] = $this->rowToArray($recordSet);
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

    /** @return array<string, string|null> */
    private function rowToArray(RecordSet $recordSet): array
    {
        return [
            'username' => (string) $recordSet->username,
            'user_id' => self::nullableString($recordSet->user_id),
            'former_user_id' => self::nullableString($recordSet->former_user_id),
            'status' => (string) $recordSet->status,
            'source' => (string) $recordSet->source,
            'note' => self::nullableString($recordSet->note),
            'claimed_at' => self::nullableString($recordSet->claimed_at),
            'updated_at' => self::nullableString($recordSet->updated_at),
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
