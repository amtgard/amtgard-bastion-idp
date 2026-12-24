<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\IdP\Services\Username\UsernameClaimConflict;

/**
 * Storage for the username registry of record (username_claims) plus the
 * users.username mirror and the shared registry_audit_log.
 *
 * A row is an associative array with keys: username (string),
 * user_id (?string), former_user_id (?string), status (string),
 * source (string), note (?string), claimed_at (?string),
 * updated_at (?string).
 */
interface UsernameClaimRepositoryInterface
{
    /** @return array<string, string|null>|null */
    public function findByUsername(string $username): ?array;

    /** @return array<string, string|null>|null */
    public function findClaimedByUserId(string $userId): ?array;

    /**
     * Insert a registry row. The username primary key and the unique
     * user_id index make this the atomic, race-safe step of a claim.
     *
     * @param array<string, string|null> $row
     *
     * @throws UsernameClaimConflict on primary-key / unique-index conflict
     */
    public function insertClaim(array $row): void;

    public function deleteClaim(string $username): void;

    /** claimed -> tombstoned, moving user_id into former_user_id. */
    public function tombstoneClaim(string $username, string $note, string $updatedAt): void;

    /** tombstoned -> claimed for the same user (rename compensation). */
    public function restoreClaim(string $username, string $userId, string $updatedAt): void;

    /** Write the denormalized mirror; empty string clears it. */
    public function updateMirror(string $userId, string $username): void;

    /**
     * @return list<array<string, string|null>>
     */
    public function searchClaims(string $query, int $limit): array;

    /** @param array<string, mixed> $details */
    public function audit(?string $actorUserId, string $action, string $subject, array $details): void;
}
