<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

use Amtgard\IdP\Persistence\Client\Repositories\UsernameClaimRepositoryInterface;
use Amtgard\IdP\Utility\Log\IdpLogging;
use DateTimeImmutable;
use Throwable;

/**
 * Canonical username registry (identity registry design §3).
 *
 * One claimed name per IDP subject, globally unique, no self-service
 * rename. username_claims is the registry of record; users.username is a
 * denormalized mirror written in the same operation so preferred_username
 * issuance needs no join.
 *
 * Atomicity: AARO's Database exposes no transaction API, so a claim is
 * insert-registry-row-first (the primary key / unique user_id index is the
 * race-safe step), then mirror, with a compensating registry delete if the
 * mirror write fails. Admin rename tombstones first (the unique user_id
 * index forbids inserting the new row while the old one still owns the
 * user) and restores the old row if the new claim or mirror fails.
 *
 * Every decision branch logs an audit-channel decision record.
 */
final class UsernameRegistry
{
    /** 3-30 chars from [a-z0-9_-], no leading/trailing separator, no dots. */
    public const PATTERN = '/^[a-z0-9][a-z0-9_-]{1,28}[a-z0-9]$/';

    /**
     * Reserved-name floor seeded by the M1 migration (design §3.2).
     * Kingdom/staff-title names are added by admins, never invented here.
     * The rows govern availability; releasing a reserved row makes the
     * name claimable again.
     *
     * @var list<string>
     */
    public const RESERVED_NAMES = [
        'admin', 'administrator', 'moderator', 'mod', 'system', 'root',
        'support', 'help', 'amtgard', 'idp', 'ork', 'rhorho', 'swordknight',
        'matrix', 'synapse', 'element', 'flarum', 'federation', 'registry',
        'official', 'staff', 'owner', 'security', 'abuse', 'postmaster',
        'webmaster', 'noreply', 'no-reply', 'everyone', 'here', 'channel',
        'room',
    ];

    /** @var null|callable(string): void */
    private $refreshTokenRevoker;

    /**
     * @param null|callable(string): void $refreshTokenRevoker
     *        revokes the user's refresh tokens after an admin
     *        rename (blocker 3); optional for unit construction.
     */
    public function __construct(
        private readonly UsernameClaimRepositoryInterface $claims,
        private readonly IdpLogging $logging,
        ?callable $refreshTokenRevoker = null,
    ) {
        $this->refreshTokenRevoker = $refreshTokenRevoker;
    }

    public static function normalize(string $raw): string
    {
        return strtolower(trim($raw));
    }

    public static function isValid(string $normalized): bool
    {
        return preg_match(self::PATTERN, $normalized) === 1;
    }

    public function claimedUsernameFor(string $userId): ?string
    {
        $row = $this->claims->findClaimedByUserId($userId);
        $username = $row['username'] ?? null;
        $this->logDecision('claimed_lookup', $username === null ? 'unclaimed' : 'claimed', [
            'user_uuid' => $userId,
            'username' => $username,
        ]);

        return $username;
    }

    public function availability(string $raw, ?string $forUserId = null): UsernameAvailability
    {
        $username = self::normalize($raw);
        if (!self::isValid($username)) {
            $this->logDecision('availability', 'invalid', ['username' => $username]);

            return new UsernameAvailability(false, 'invalid', $username);
        }

        $row = $this->claims->findByUsername($username);
        if ($row === null) {
            $this->logDecision('availability', 'ok', ['username' => $username]);

            return new UsernameAvailability(true, 'ok', $username);
        }

        if ($forUserId !== null && $row['status'] === 'claimed' && $row['user_id'] === $forUserId) {
            $this->logDecision('availability', 'ok_own_claim', [
                'username' => $username,
                'user_uuid' => $forUserId,
            ]);

            return new UsernameAvailability(true, 'ok', $username);
        }

        // Collapsed reason for non-admins; the real status stays in the log.
        $this->logDecision('availability', 'unavailable', [
            'username' => $username,
            'status' => $row['status'],
        ]);

        return new UsernameAvailability(false, 'unavailable', $username);
    }

    public function claim(string $userId, string $raw): UsernameClaimResult
    {
        return $this->claimWithSource($userId, $raw, 'self', null);
    }

    /**
     * Synthetic gate account claim (design §7): same race-safe claim,
     * recorded with source='synthetic' so the reserved-for-testing
     * handle is operator-visible in the registry and audit log. Only
     * the fail-closed CLI seed calls this; there is no HTTP surface.
     */
    public function claimSynthetic(string $userId, string $raw): UsernameClaimResult
    {
        return $this->claimWithSource($userId, $raw, 'synthetic', 'Synthetic gate account (M7)');
    }

    /**
     * True only when this user already owns $raw via a synthetic
     * seed claim. The seeder uses it to refuse converging (and
     * password-resetting) a pre-existing non-synthetic account
     * that happens to share the synthetic email/username.
     */
    public function syntheticClaimOwnedBy(string $userId, string $raw): bool
    {
        $row = $this->claims->findClaimedByUserId($userId);

        return $row !== null
            && ($row['username'] ?? null) === self::normalize($raw)
            && ($row['source'] ?? null) === 'synthetic';
    }

    private function claimWithSource(
        string $userId,
        string $raw,
        string $source,
        ?string $note,
    ): UsernameClaimResult {
        $username = self::normalize($raw);
        if (!self::isValid($username)) {
            $this->logDecision('claim', 'invalid', ['username' => $username, 'user_uuid' => $userId]);

            return new UsernameClaimResult(false, 'invalid', $username);
        }

        $existing = $this->claims->findClaimedByUserId($userId);
        if ($existing !== null) {
            return $this->alreadyClaimedResult($userId, $username, (string) $existing['username']);
        }

        $row = $this->claims->findByUsername($username);
        if ($row !== null) {
            $this->logDecision('claim', 'unavailable', [
                'username' => $username,
                'user_uuid' => $userId,
                'status' => $row['status'],
            ]);

            return new UsernameClaimResult(false, 'unavailable', $username);
        }

        try {
            $this->claims->insertClaim($this->claimRow($username, $userId, $source, $note));
        } catch (UsernameClaimConflict) {
            return $this->claimConflictResult($userId, $username);
        }

        try {
            $this->claims->updateMirror($userId, $username);
            if ($this->claims->mirrorUsername($userId) !== $username) {
                throw new \RuntimeException('mirror_write_not_visible');
            }
        } catch (Throwable $e) {
            return $this->compensateFailedClaim($userId, $username, $e);
        }

        $this->auditBestEffort($userId, 'username_claimed', $username, ['source' => $source]);
        $this->logDecision('claim', 'claimed', [
            'username' => $username,
            'user_uuid' => $userId,
            'source' => $source,
        ]);

        return new UsernameClaimResult(true, 'claimed', $username);
    }

    /**
     * Admin rename exception (design §3.3): tombstone the old name forever,
     * claim the new name for the same user, update the mirror. Reason is
     * required. Matrix localparts do not follow a rename.
     */
    public function adminRename(
        string $actorUserId,
        string $oldRaw,
        string $newRaw,
        string $note,
    ): UsernameClaimResult {
        $old = self::normalize($oldRaw);
        $new = self::normalize($newRaw);
        $note = trim($note);

        if ($note === '') {
            $this->logDecision('rename', 'note_required', ['username' => $old, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'note_required', $old);
        }
        if (!self::isValid($new)) {
            $this->logDecision('rename', 'invalid', ['username' => $new, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'invalid', $new);
        }
        if ($new === $old) {
            $this->logDecision('rename', 'same_name', ['username' => $old, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'same_name', $old);
        }

        $oldRow = $this->claims->findByUsername($old);
        if ($oldRow === null || $oldRow['status'] !== 'claimed' || $oldRow['user_id'] === null) {
            $this->logDecision('rename', 'not_claimed', [
                'username' => $old,
                'actor_uuid' => $actorUserId,
                'status' => $oldRow['status'] ?? null,
            ]);

            return new UsernameClaimResult(false, 'not_claimed', $old);
        }
        $userId = (string) $oldRow['user_id'];

        $newRow = $this->claims->findByUsername($new);
        if ($newRow !== null) {
            $this->logDecision('rename', 'unavailable', [
                'username' => $new,
                'actor_uuid' => $actorUserId,
                'status' => $newRow['status'],
            ]);

            return new UsernameClaimResult(false, 'unavailable', $new);
        }

        $now = $this->now();
        $this->claims->tombstoneClaim($old, $note, $now);
        $tombstoned = $this->claims->findByUsername($old);
        if ($tombstoned === null || $tombstoned['status'] !== 'tombstoned'
                || ($tombstoned['former_user_id'] ?? null) !== $userId) {
            $this->logDecision('rename', 'tombstone_predicate_failed', [
                'username' => $old,
                'actor_uuid' => $actorUserId,
            ]);

            return new UsernameClaimResult(false, 'rename_failed', $old);
        }
        try {
            $this->claims->insertClaim($this->claimRow($new, $userId, 'admin', $note));
            $this->claims->updateMirror($userId, $new);
            if ($this->claims->mirrorUsername($userId) !== $new) {
                throw new \RuntimeException('mirror_write_not_visible');
            }
        } catch (UsernameClaimConflict) {
            $this->restoreAfterFailedRename($old, $userId);
            $this->logDecision('rename', 'unavailable_conflict', [
                'username' => $new,
                'actor_uuid' => $actorUserId,
            ]);

            return new UsernameClaimResult(false, 'unavailable', $new);
        } catch (Throwable $e) {
            $this->compensateFailedRename($old, $new, $userId, $e);
            $this->logDecision('rename', 'rename_failed', [
                'username' => $new,
                'actor_uuid' => $actorUserId,
                'exception_class' => $e::class,
            ]);

            return new UsernameClaimResult(false, 'rename_failed', $new);
        }

        if ($this->refreshTokenRevoker !== null) {
            try {
                ($this->refreshTokenRevoker)($userId);
            } catch (Throwable $e) {
                $this->logging->audit()->error('refresh token revocation after rename failed', [
                    'user_uuid' => $userId,
                    'exception_class' => $e::class,
                ]);
            }
        }
        $this->auditBestEffort($actorUserId, 'username_tombstoned', $old, [
            'user_uuid' => $userId,
            'renamed_to' => $new,
            'note' => $note,
        ]);
        $this->auditBestEffort($actorUserId, 'username_claimed', $new, [
            'source' => 'admin',
            'user_uuid' => $userId,
            'renamed_from' => $old,
            'note' => $note,
        ]);
        $this->logDecision('rename', 'renamed', [
            'username' => $new,
            'former_username' => $old,
            'actor_uuid' => $actorUserId,
            'user_uuid' => $userId,
        ]);

        return new UsernameClaimResult(true, 'renamed', $new);
    }

    public function reserve(string $actorUserId, string $raw, string $note): UsernameClaimResult
    {
        $username = self::normalize($raw);
        $note = trim($note);
        if ($note === '') {
            $this->logDecision('reserve', 'note_required', ['username' => $username, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'note_required', $username);
        }
        if (!self::isValid($username)) {
            $this->logDecision('reserve', 'invalid', ['username' => $username, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'invalid', $username);
        }

        $row = $this->claims->findByUsername($username);
        if ($row !== null) {
            $this->logDecision('reserve', 'unavailable', [
                'username' => $username,
                'actor_uuid' => $actorUserId,
                'status' => $row['status'],
            ]);

            return new UsernameClaimResult(false, 'unavailable', $username);
        }

        try {
            $now = $this->now();
            $this->claims->insertClaim([
                'username' => $username,
                'user_id' => null,
                'former_user_id' => null,
                'status' => 'reserved',
                'source' => 'admin',
                'note' => $note,
                'claimed_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UsernameClaimConflict) {
            $this->logDecision('reserve', 'unavailable_conflict', [
                'username' => $username,
                'actor_uuid' => $actorUserId,
            ]);

            return new UsernameClaimResult(false, 'unavailable', $username);
        }

        $this->auditBestEffort($actorUserId, 'username_reserved', $username, ['note' => $note]);
        $this->logDecision('reserve', 'reserved', ['username' => $username, 'actor_uuid' => $actorUserId]);

        return new UsernameClaimResult(true, 'reserved', $username);
    }

    public function release(string $actorUserId, string $raw, string $note): UsernameClaimResult
    {
        $username = self::normalize($raw);
        $note = trim($note);
        if ($note === '') {
            $this->logDecision('release', 'note_required', ['username' => $username, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'note_required', $username);
        }

        $row = $this->claims->findByUsername($username);
        if ($row === null) {
            $this->logDecision('release', 'not_found', ['username' => $username, 'actor_uuid' => $actorUserId]);

            return new UsernameClaimResult(false, 'not_found', $username);
        }
        if ($row['status'] !== 'reserved') {
            $this->logDecision('release', 'not_reserved', [
                'username' => $username,
                'actor_uuid' => $actorUserId,
                'status' => $row['status'],
            ]);

            return new UsernameClaimResult(false, 'not_reserved', $username);
        }

        $this->claims->deleteClaimIfOwned($username, null, 'reserved');
        $this->auditBestEffort($actorUserId, 'username_released', $username, ['note' => $note]);
        $this->logDecision('release', 'released', ['username' => $username, 'actor_uuid' => $actorUserId]);

        return new UsernameClaimResult(true, 'released', $username);
    }

    /**
     * Admin search/list. Empty query lists from the start of the registry.
     *
     * @return list<array<string, string|null>>
     */
    public function search(string $query, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->claims->searchClaims(self::normalize($query), $limit);
        $this->logDecision('search', 'listed', ['query' => self::normalize($query), 'count' => count($rows)]);

        return $rows;
    }

    /**
     * Relying-party global people search over the denormalized
     * user_search_index: partial (prefix) match on claimed
     * username, name / name word, or email. Email is a search key
     * only and never returns. Minimum 2 chars; wildcards and
     * control characters are rejected (null -> caller 400s).
     *
     * @return list<array{username: string, name: string|null, primary_host: string|null}>|null
     */
    public function searchPeople(string $raw, int $limit = 10): ?array
    {
        $prefix = strtolower(trim((string) preg_replace('/\s+/', ' ', $raw)));
        if (strlen($prefix) < 2 || strlen($prefix) > 255
            || preg_match("/^[a-z0-9][a-z0-9@._' -]*$/", $prefix) !== 1) {
            $this->logDecision('search_people', 'invalid', [
                'prefix_length' => strlen($prefix),
            ]);

            return null;
        }
        $limit = max(1, min(10, $limit));
        $rows = $this->claims->searchIndexByPrefix($prefix, $limit);
        $this->logDecision('search_people', 'listed', [
            'prefix' => $prefix,
            'count' => count($rows),
        ]);

        return $rows;
    }

    private function alreadyClaimedResult(string $userId, string $requested, string $owned): UsernameClaimResult
    {
        if ($owned === $requested) {
            // Idempotent re-submit of the same name; re-assert the mirror.
            try {
                $this->claims->updateMirror($userId, $owned);
                if ($this->claims->mirrorUsername($userId) !== $owned) {
                    throw new \RuntimeException('mirror_write_not_visible');
                }
            } catch (Throwable $e) {
                $this->logDecision('claim', 'mirror_failed', [
                    'username' => $owned,
                    'user_uuid' => $userId,
                    'exception_class' => $e::class,
                ]);

                return new UsernameClaimResult(false, 'mirror_failed', $owned);
            }
            $this->logDecision('claim', 'already_claimed_same', [
                'username' => $owned,
                'user_uuid' => $userId,
            ]);

            return new UsernameClaimResult(true, 'already_claimed', $owned);
        }

        $this->logDecision('claim', 'already_claimed_other', [
            'username' => $requested,
            'owned_username' => $owned,
            'user_uuid' => $userId,
        ]);

        return new UsernameClaimResult(false, 'already_claimed', $owned);
    }

    private function claimConflictResult(string $userId, string $username): UsernameClaimResult
    {
        $existing = $this->claims->findClaimedByUserId($userId);
        if ($existing !== null) {
            $this->logDecision('claim', 'conflict_own_claim', [
                'username' => $username,
                'user_uuid' => $userId,
            ]);

            return $this->alreadyClaimedResult($userId, $username, (string) $existing['username']);
        }

        $this->logDecision('claim', 'unavailable_conflict', [
            'username' => $username,
            'user_uuid' => $userId,
        ]);

        return new UsernameClaimResult(false, 'unavailable', $username);
    }

    private function compensateFailedClaim(string $userId, string $username, Throwable $cause): UsernameClaimResult
    {
        try {
            $this->claims->deleteClaimIfOwned($username, $userId, 'claimed');
            $this->auditBestEffort($userId, 'username_claim_compensated', $username, [
                'reason' => 'mirror_failed',
            ]);
            $this->logDecision('claim', 'mirror_failed_compensated', [
                'username' => $username,
                'user_uuid' => $userId,
                'exception_class' => $cause::class,
            ]);
        } catch (Throwable $compensationFailure) {
            $this->logging->audit()->critical('username registry compensation failed', [
                'action' => 'claim',
                'username' => $username,
                'user_uuid' => $userId,
                'exception_class' => $compensationFailure::class,
            ]);
        }

        return new UsernameClaimResult(false, 'mirror_failed', $username);
    }

    private function restoreAfterFailedRename(string $old, string $userId): void
    {
        try {
            $this->claims->restoreClaim($old, $userId, $this->now());
        } catch (Throwable $e) {
            $this->logging->audit()->critical('username registry compensation failed', [
                'action' => 'rename_restore',
                'username' => $old,
                'user_uuid' => $userId,
                'exception_class' => $e::class,
            ]);
        }
    }

    private function compensateFailedRename(string $old, string $new, string $userId, Throwable $cause): void
    {
        try {
            $this->claims->deleteClaimIfOwned($new, $userId, 'claimed');
            $this->claims->restoreClaim($old, $userId, $this->now());
            $this->claims->updateMirror($userId, $old);
            $this->auditBestEffort($userId, 'username_rename_compensated', $old, [
                'attempted_username' => $new,
                'reason' => 'rename_failed',
            ]);
        } catch (Throwable $compensationFailure) {
            $this->logging->audit()->critical('username registry compensation failed', [
                'action' => 'rename',
                'username' => $old,
                'attempted_username' => $new,
                'user_uuid' => $userId,
                'exception_class' => $compensationFailure::class,
                'cause_class' => $cause::class,
            ]);
        }
    }

    /**
     * Audit rows are operator visibility, not the invariant: registry +
     * mirror consistency wins, so an audit failure is logged, not fatal.
     *
     * @param array<string, mixed> $details
     */
    private function auditBestEffort(?string $actorUserId, string $action, string $subject, array $details): void
    {
        try {
            $this->claims->audit($actorUserId, $action, $subject, $details);
        } catch (Throwable $e) {
            $this->logging->audit()->error('username registry audit write failed', [
                'audit_action' => $action,
                'subject' => $subject,
                'exception_class' => $e::class,
            ]);
        }
    }

    /** @return array<string, string|null> */
    private function claimRow(string $username, string $userId, string $source, ?string $note): array
    {
        $now = $this->now();

        return [
            'username' => $username,
            'user_id' => $userId,
            'former_user_id' => null,
            'status' => 'claimed',
            'source' => $source,
            'note' => $note,
            'claimed_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $context */
    private function logDecision(string $action, string $outcome, array $context): void
    {
        $this->logging->audit()->info('username registry decision', array_merge(
            ['action' => $action, 'outcome' => $outcome],
            $context,
        ));
    }
}
