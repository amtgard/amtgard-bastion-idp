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
 * The amtgard_primary_home claim (host domain) is emitted in id_token
 * and userinfo only when visibility is public AND the host is active.
 * Private is stored-only in v1; a suspended/removed primary host omits
 * the claim while the preference is retained for reinstatement.
 *
 * Every decision branch logs a decision record and is asserted in tests.
 */
final class PrimaryHome
{
    public const CLAIM = 'amtgard_primary_home';
    /** @var list<string> */
    public const VISIBILITIES = ['private', 'public'];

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
     *     visibility: string,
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
        $visibility = $this->normalizeVisibility($preference['primary_home_visibility'] ?? null);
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
            'visibility' => $visibility,
            'active_hosts' => count($activeHosts),
            'host_status' => $primaryHost['status'] ?? null,
        ]);

        return [
            'hosts' => $activeHosts,
            'primaryHostId' => $primaryHostId,
            'visibility' => $visibility,
            'primaryHost' => $primaryHost,
        ];
    }

    /**
     * Set, clear, or re-visibility the preference. Selecting a host
     * requires it to exist and be active; keeping the already-selected
     * host is always allowed, even if it has since been suspended or
     * removed, so a visibility toggle never forces a clear.
     */
    public function update(string $userUuid, ?int $primaryHostId, string $visibility): PrimaryHomeResult
    {
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            $this->logDecision('update', 'invalid_visibility', [
                'user_uuid' => $userUuid,
                'primary_host_id' => $primaryHostId,
            ]);

            return new PrimaryHomeResult(false, 'invalid_visibility', $primaryHostId, 'private');
        }

        $preference = $this->preferences->preferenceForUser($userUuid);
        $currentHostId = isset($preference['primary_host_id'])
            ? (int) $preference['primary_host_id']
            : null;
        $currentVisibility = $this->normalizeVisibility($preference['primary_home_visibility'] ?? null);

        if ($primaryHostId !== null && $primaryHostId !== $currentHostId) {
            $host = $this->hosts->findById($primaryHostId);
            if ($host === null) {
                $this->logDecision('update', 'host_not_found', [
                    'user_uuid' => $userUuid,
                    'primary_host_id' => $primaryHostId,
                ]);

                return new PrimaryHomeResult(false, 'host_not_found', $currentHostId, $currentVisibility);
            }
            if (($host['status'] ?? null) !== 'active') {
                $this->logDecision('update', 'host_not_active', [
                    'user_uuid' => $userUuid,
                    'primary_host_id' => $primaryHostId,
                    'host_status' => $host['status'] ?? null,
                ]);

                return new PrimaryHomeResult(false, 'host_not_active', $currentHostId, $currentVisibility);
            }
        }

        if ($primaryHostId === $currentHostId && $visibility === $currentVisibility) {
            $this->logDecision('update', 'unchanged', [
                'user_uuid' => $userUuid,
                'primary_host_id' => $primaryHostId,
                'visibility' => $visibility,
            ]);

            return new PrimaryHomeResult(true, 'unchanged', $primaryHostId, $visibility);
        }

        $this->preferences->updatePreference($userUuid, $primaryHostId, $visibility);
        $reason = $primaryHostId === null ? 'cleared' : 'updated';
        $this->logDecision('update', $reason, [
            'user_uuid' => $userUuid,
            'primary_host_id' => $primaryHostId,
            'previous_host_id' => $currentHostId,
            'visibility' => $visibility,
            'retained_inactive' => $primaryHostId !== null
                && $primaryHostId === $currentHostId
                && ($preference['status'] ?? null) !== 'active',
        ]);

        return new PrimaryHomeResult(true, $reason, $primaryHostId, $visibility);
    }

    /**
     * The public claim value, or null when it must be omitted: no
     * preference, private visibility (stored-only), or a host that is
     * not currently active. Private never leaks through this path.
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
        if ($this->normalizeVisibility($preference['primary_home_visibility'] ?? null) !== 'public') {
            $this->logClaimDecision('private', $userUuid);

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

    private function normalizeVisibility(mixed $visibility): string
    {
        return $visibility === 'public' ? 'public' : 'private';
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
