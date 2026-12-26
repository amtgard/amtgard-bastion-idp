<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepositoryInterface;
use Amtgard\IdP\Utility\Log\IdpLogging;

/**
 * Primary-home preference (identity registry design §5): an optional
 * routing/discovery preference naming the host where the user is
 * reachable. It moves and merges nothing, confers no membership, and
 * grants no rights anywhere (design invariant 4) — changing it is a
 * preference edit, never provisioning.
 *
 * Primary home is ALWAYS PUBLIC when set (Noah 2026-12-26: kingdom
 * host affiliation is not sensitive — it is public in ORK — so there
 * is no private/public toggle). The amtgard_primary_home claim (host
 * domain) is emitted in id_token and userinfo whenever a primary
 * host is set and that host is active, regardless of the deprecated
 * users.primary_home_visibility column (kept, always written
 * 'public', only so a code rollback stays consistent). A
 * suspended/removed primary host omits the claim while the
 * preference is retained for reinstatement.
 *
 * Every decision branch logs a decision record and is asserted in tests.
 */
final class PrimaryHome
{
    public const CLAIM = 'amtgard_primary_home';

    public function __construct(
        private readonly PrimaryHomeRepositoryInterface $preferences,
        private readonly HostRepositoryInterface $hosts,
        private readonly IdpLogging $logging,
    ) {
    }

    /**
     * Profile-card state: selectable (active) hosts plus the current
     * preference, whose host may be inactive (retained, claim omitted).
     *
     * @return array{
     *     hosts: list<array<string, string|int|null>>,
     *     primaryHostId: int|null,
     *     primaryHost: array<string, string|int|null>|null,
     * }
     */
    public function profileState(string $userUuid): array
    {
        $preference = $this->preferences->preferenceForUser($userUuid);
        $activeHosts = array_values(array_filter(
            $this->hosts->listHosts(),
            static fn (array $host): bool => ($host['status'] ?? null) === 'active',
        ));

        $primaryHostId = isset($preference['primary_host_id'])
            ? (int) $preference['primary_host_id']
            : null;
        $primaryHost = null;
        if ($primaryHostId !== null && ($preference['host_id'] ?? null) !== null) {
            $primaryHost = [
                'id' => (int) $preference['host_id'],
                'domain' => $preference['domain'] ?? null,
                'display_name' => $preference['display_name'] ?? null,
                'environment' => $preference['environment'] ?? null,
                'status' => $preference['status'] ?? null,
            ];
        }

        $this->logDecision('profile_state', $primaryHostId === null ? 'none' : 'selected', [
            'user_uuid' => $userUuid,
            'primary_host_id' => $primaryHostId,
            'active_hosts' => count($activeHosts),
            'host_status' => $primaryHost['status'] ?? null,
        ]);

        return [
            'hosts' => $activeHosts,
            'primaryHostId' => $primaryHostId,
            'primaryHost' => $primaryHost,
        ];
    }

    /**
     * Set or clear the preference (always public when set; there is
     * no visibility choice). Selecting a host requires it to exist
     * and be active; re-saving the already-selected host is always
     * allowed, even if it has since been suspended or removed, so
     * saving the form never forces a clear.
     */
    public function update(string $userUuid, ?int $primaryHostId): PrimaryHomeResult
    {
        $preference = $this->preferences->preferenceForUser($userUuid);
        $currentHostId = isset($preference['primary_host_id'])
            ? (int) $preference['primary_host_id']
            : null;

        if ($primaryHostId !== null && $primaryHostId !== $currentHostId) {
            $host = $this->hosts->findById($primaryHostId);
            if ($host === null) {
                $this->logDecision('update', 'host_not_found', [
                    'user_uuid' => $userUuid,
                    'primary_host_id' => $primaryHostId,
                ]);

                return new PrimaryHomeResult(false, 'host_not_found', $currentHostId);
            }
            if (($host['status'] ?? null) !== 'active') {
                $this->logDecision('update', 'host_not_active', [
                    'user_uuid' => $userUuid,
                    'primary_host_id' => $primaryHostId,
                    'host_status' => $host['status'] ?? null,
                ]);

                return new PrimaryHomeResult(false, 'host_not_active', $currentHostId);
            }
        }

        if ($primaryHostId === $currentHostId) {
            $this->logDecision('update', 'unchanged', [
                'user_uuid' => $userUuid,
                'primary_host_id' => $primaryHostId,
            ]);

            return new PrimaryHomeResult(true, 'unchanged', $primaryHostId);
        }

        $this->preferences->updatePreference($userUuid, $primaryHostId);
        $reason = $primaryHostId === null ? 'cleared' : 'updated';
        $this->logDecision('update', $reason, [
            'user_uuid' => $userUuid,
            'primary_host_id' => $primaryHostId,
            'previous_host_id' => $currentHostId,
            'retained_inactive' => $primaryHostId !== null
                && $primaryHostId === $currentHostId
                && ($preference['status'] ?? null) !== 'active',
        ]);

        return new PrimaryHomeResult(true, $reason, $primaryHostId);
    }

    /**
     * The claim value, or null when it must be omitted: no primary
     * host set, or a host that is not currently active. Primary
     * home is always public when set — the deprecated visibility
     * column is never consulted here.
     */
    public function publicClaimDomain(?string $userUuid): ?string
    {
        if ($userUuid === null || trim($userUuid) === '') {
            $this->logClaimDecision('missing_user', null);

            return null;
        }

        $preference = $this->preferences->preferenceForUser($userUuid);
        if ($preference === null || ($preference['primary_host_id'] ?? null) === null) {
            $this->logClaimDecision('no_preference', $userUuid);

            return null;
        }
        $domain = $preference['domain'] ?? null;
        if (($preference['status'] ?? null) !== 'active' || !is_string($domain) || $domain === '') {
            $this->logClaimDecision('host_inactive', $userUuid, [
                'host_status' => $preference['status'] ?? null,
            ]);

            return null;
        }

        $this->logClaimDecision('public', $userUuid, ['domain' => $domain]);

        return $domain;
    }

    /** @param array<string, mixed> $context */
    private function logDecision(string $action, string $outcome, array $context): void
    {
        $this->logging->audit()->info('primary home decision', array_merge($context, [
            'action' => $action,
            'outcome' => $outcome,
        ]));
    }

    /** @param array<string, mixed> $context */
    private function logClaimDecision(string $outcome, ?string $userUuid, array $context = []): void
    {
        $this->logging->app()->debug('primary home claim decision', array_merge($context, [
            'outcome' => $outcome,
            'user_uuid' => $userUuid,
        ]));
    }
}
