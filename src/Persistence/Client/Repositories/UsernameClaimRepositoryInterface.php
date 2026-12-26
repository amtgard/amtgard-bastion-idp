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

    /**
     * Compensation delete with owner/status predicates (blocker 6):
     * removes the row only if it is still exactly the row the
     * caller created/owns, never a row another user claimed in
     * the meantime. $userId null matches a NULL owner (reserved).
     */
    public function deleteClaimIfOwned(string $username, ?string $userId, string $status): void;

    /** claimed -> tombstoned, moving user_id into former_user_id. */
    public function tombstoneClaim(string $username, string $note, string $updatedAt): void;

    /** tombstoned -> claimed for the same user (rename compensation). */
    public function restoreClaim(string $username, string $userId, string $updatedAt): void;

    /** Write the denormalized mirror; empty string clears it. */
    public function updateMirror(string $userId, string $username): void;

    /** Read the mirror back so callers can verify the write landed. */
    public function mirrorUsername(string $userId): ?string;

    /**
     * @return list<array<string, string|null>>
     */
    public function searchClaims(string $query, int $limit): array;

    /**
     * Partial people search over the denormalized user_search_index
     * (key/username/name/email/primary_home): prefix match on
     * username, name (or a name word), or email. Email is a search
     * key only and is never selected. Only rows with a claimed
     * username return.
     *
     * @return list<array{username: string, name: string|null, primary_host: string|null}>
     */
    public function searchIndexByPrefix(string $prefix, int $limit): array;

    /** @param array<string, mixed> $details */
    public function audit(?string $actorUserId, string $action, string $subject, array $details): void;
}
