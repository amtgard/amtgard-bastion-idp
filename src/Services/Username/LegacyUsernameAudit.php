<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

/**
 * Read-only audit of the legacy users.username column (design §3.4) and,
 * once the registry exists, mirror/registry reconciliation (§3.1).
 *
 * Pure analysis over fetched rows so bin/audit-legacy-usernames.php stays a
 * thin SELECT + print shell and every branch is unit-covered.
 */
final class LegacyUsernameAudit
{
    /**
     * @param list<array{user_id: string|null, username: string|null}> $userRows
     * @param list<array<string, string|null>> $claimRows username_claims rows, empty pre-migration
     * @return array{
     *     total_users: int,
     *     non_empty: int,
     *     duplicates: array<string, list<string>>,
     *     invalid: list<array{user_id: string|null, username: string}>,
     *     reserved_collisions: list<array{user_id: string|null, username: string}>,
     *     backfillable: list<array{user_id: string, username: string}>,
     *     mirror_divergence: list<array{user_id: string|null, mirror: string, claimed: string|null}>
     * }
     */
    public static function analyze(array $userRows, array $claimRows = []): array
    {
        $nonEmpty = [];
        foreach ($userRows as $row) {
            $username = trim((string) ($row['username'] ?? ''));
            if ($username !== '') {
                $nonEmpty[] = ['user_id' => $row['user_id'] ?? null, 'username' => $username];
            }
        }

        $byNormalized = [];
        foreach ($nonEmpty as $row) {
            $byNormalized[UsernameRegistry::normalize($row['username'])][] = $row;
        }

        $duplicates = [];
        foreach ($byNormalized as $normalized => $rows) {
            if (count($rows) > 1) {
                $duplicates[$normalized] = array_map(
                    static fn (array $row): string => (string) $row['user_id'],
                    $rows,
                );
            }
        }

        $invalid = [];
        $reservedCollisions = [];
        $backfillable = [];
        foreach ($nonEmpty as $row) {
            $normalized = UsernameRegistry::normalize($row['username']);
            if (!UsernameRegistry::isValid($normalized)) {
                $invalid[] = $row;
                continue;
            }
            if (in_array($normalized, UsernameRegistry::RESERVED_NAMES, true)) {
                $reservedCollisions[] = $row;
                continue;
            }
            if (!isset($duplicates[$normalized]) && $row['user_id'] !== null) {
                $backfillable[] = ['user_id' => (string) $row['user_id'], 'username' => $normalized];
            }
        }

        return [
            'total_users' => count($userRows),
            'non_empty' => count($nonEmpty),
            'duplicates' => $duplicates,
            'invalid' => $invalid,
            'reserved_collisions' => $reservedCollisions,
            'backfillable' => $backfillable,
            'mirror_divergence' => self::mirrorDivergence($userRows, $claimRows),
        ];
    }

    /**
     * @param list<array{user_id: string|null, username: string|null}> $userRows
     * @param list<array<string, string|null>> $claimRows
     * @return list<array{user_id: string|null, mirror: string, claimed: string|null}>
     */
    private static function mirrorDivergence(array $userRows, array $claimRows): array
    {
        $claimedByUser = [];
        foreach ($claimRows as $claim) {
            if ($claim['status'] === 'claimed' && $claim['user_id'] !== null) {
                $claimedByUser[(string) $claim['user_id']] = (string) $claim['username'];
            }
        }

        $divergence = [];
        $seenUsers = [];
        foreach ($userRows as $row) {
            $userId = $row['user_id'] ?? null;
            $mirror = trim((string) ($row['username'] ?? ''));
            $claimed = $userId === null ? null : ($claimedByUser[(string) $userId] ?? null);
            if ($userId !== null) {
                $seenUsers[(string) $userId] = true;
            }
            if ($mirror !== ($claimed ?? '')) {
                $divergence[] = ['user_id' => $userId, 'mirror' => $mirror, 'claimed' => $claimed];
            }
        }
        foreach ($claimedByUser as $userId => $claimed) {
            if (!isset($seenUsers[$userId])) {
                $divergence[] = ['user_id' => $userId, 'mirror' => '', 'claimed' => $claimed];
            }
        }

        return $divergence;
    }
}
