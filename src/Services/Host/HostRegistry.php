<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Utility\Log\IdpLogging;
use DateTimeImmutable;
use Throwable;

/**
 * Host registry (identity registry design §4): a signed-directory /
 * federation-allowlist source of record, never authorization. Join
 * policy is declared by the host; the registry only publishes it.
 * Neither this service nor the tables grant anything inside a host.
 *
 * Every mutation increments the host_registry_meta serial and writes
 * registry_audit_log; a no-op update (identical values — the seed
 * re-run case) does neither, so seeding is idempotent. Domain and
 * environment are immutable after create: a domain change is a new
 * host, and a staging host must never be edited into the prod
 * allowlist (design invariant 5). Status transitions require a reason.
 *
 * Every decision branch logs an audit-channel decision record.
 */
final class HostRegistry
{
    /** @var list<string> */
    public const ENVIRONMENTS = ['prod', 'staging'];
    /** @var list<string> */
    public const STATUSES = ['pending', 'active', 'suspended', 'removed'];
    /** @var list<string> */
    public const JOIN_POLICIES = ['open', 'approval', 'invite_only'];

    /** @var list<string> */
    private const URL_FIELDS = ['flarum_url', 'matrix_homeserver_url', 'mas_issuer', 'element_url'];
    /** @var list<string> */
    private const OPTIONAL_FIELDS = [
        'community', 'flarum_url', 'matrix_server_name', 'matrix_homeserver_url',
        'mas_issuer', 'element_url', 'admin_contact', 'signing_key_fingerprint',
    ];
    /** Fields compared for change detection (status_reason handled apart). */
    private const COMPARED_FIELDS = [
        'display_name', 'community', 'status', 'join_policy', 'flarum_url',
        'matrix_server_name', 'matrix_homeserver_url', 'mas_issuer',
        'element_url', 'admin_contact', 'signing_key_fingerprint',
    ];

    private const DOMAIN_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?'
        . '(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
    private const CLIENT_ID_PATTERN = '/^[A-Za-z0-9._-]{1,255}$/';

    public function __construct(
        private readonly HostRepositoryInterface $hosts,
        private readonly IdpLogging $logging,
    ) {
    }

    public static function normalizeDomain(string $raw): string
    {
        return rtrim(strtolower(trim($raw)), '.');
    }

    public static function isValidDomain(string $normalized): bool
    {
        return strlen($normalized) <= 253
            && preg_match(self::DOMAIN_PATTERN, $normalized) === 1;
    }

    /**
     * @return array{hosts: list<array<string, mixed>>, serial: int}
     */
    public function list(): array
    {
        $hosts = array_map(fn (array $row): array => $this->decode($row), $this->hosts->listHosts());
        $serial = $this->hosts->currentSerial();
        $this->logDecision('list', 'listed', ['count' => count($hosts), 'serial' => $serial]);

        return ['hosts' => $hosts, 'serial' => $serial];
    }

    public function currentSerial(): int
    {
        return $this->hosts->currentSerial();
    }

    /** @param array<string, mixed> $input */
    public function create(?string $actorUserId, array $input): HostMutationResult
    {
        [$row, $error] = $this->validate($input, null);
        if ($row === null) {
            $this->logDecision('create', (string) $error, ['actor_uuid' => $actorUserId]);

            return new HostMutationResult(false, (string) $error, null, $this->hosts->currentSerial());
        }

        if ($row['status'] !== 'pending'
                && ($row['status_reason'] === null || $row['status_reason'] === '')) {
            $this->logDecision('create', 'status_reason_required', [
                'domain' => $row['domain'],
                'to_status' => $row['status'],
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'status_reason_required', null, $this->hosts->currentSerial());
        }

        if ($this->hosts->findByDomain($row['domain']) !== null) {
            $this->logDecision('create', 'domain_taken', [
                'domain' => $row['domain'],
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'domain_taken', null, $this->hosts->currentSerial());
        }

        $now = $this->now();
        $row['status_changed_at'] = $now;
        $row['created_at'] = $now;
        $row['updated_at'] = $now;
        try {
            $this->hosts->insertHost($this->encode($row));
        } catch (HostConflict) {
            $this->logDecision('create', 'domain_taken_conflict', [
                'domain' => $row['domain'],
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'domain_taken', null, $this->hosts->currentSerial());
        }

        $serial = $this->hosts->incrementSerial($now);
        $host = $this->decode((array) $this->hosts->findByDomain($row['domain']));
        $this->auditBestEffort($actorUserId, 'host_created', $row['domain'], [
            'environment' => $row['environment'],
            'status' => $row['status'],
            'status_reason' => $row['status_reason'],
            'join_policy' => $row['join_policy'],
            'serial' => $serial,
        ]);
        $this->logDecision('create', 'created', [
            'domain' => $row['domain'],
            'environment' => $row['environment'],
            'status' => $row['status'],
            'serial' => $serial,
            'actor_uuid' => $actorUserId,
        ]);

        return new HostMutationResult(true, 'created', $host, $serial);
    }

    /** @param array<string, mixed> $input */
    public function update(?string $actorUserId, int $id, array $input): HostMutationResult
    {
        $existing = $this->hosts->findById($id);
        if ($existing === null) {
            $this->logDecision('update', 'not_found', ['host_id' => $id, 'actor_uuid' => $actorUserId]);

            return new HostMutationResult(false, 'not_found', null, $this->hosts->currentSerial());
        }

        return $this->applyUpdate($actorUserId, $this->decode($existing), $input, 'update');
    }

    /**
     * Idempotent seed upsert by domain (design §4.2): operator-supplied
     * values, merged over the existing row for omitted keys. Re-running
     * with identical values is a no-op — no serial bump, no audit row.
     *
     * @param array<string, mixed> $input
     */
    public function upsertSeed(?string $actorUserId, array $input): HostMutationResult
    {
        $domain = self::normalizeDomain(self::inputString($input, 'domain'));
        $existing = $domain === '' ? null : $this->hosts->findByDomain($domain);
        if ($existing === null) {
            $result = $this->create($actorUserId, $input);
            $this->logDecision('seed_upsert', $result->reason, [
                'domain' => $domain,
                'actor_uuid' => $actorUserId,
            ]);

            return $result;
        }

        $decoded = $this->decode($existing);
        $merged = $decoded;
        foreach ($input as $key => $value) {
            $merged[$key] = $value;
        }
        // A seed that does not mention status_reason keeps the recorded
        // one; a status change in the seed must carry its own reason.
        if (!array_key_exists('status_reason', $input)
            && ($input['status'] ?? $decoded['status']) !== $decoded['status']) {
            $merged['status_reason'] = '';
        }
        $result = $this->applyUpdate($actorUserId, $decoded, $merged, 'seed_upsert');
        $this->logDecision('seed_upsert', $result->reason, [
            'domain' => $domain,
            'actor_uuid' => $actorUserId,
        ]);

        return $result;
    }

    /**
     * @param array<string, mixed> $existing decoded row
     * @param array<string, mixed> $input
     */
    private function applyUpdate(
        ?string $actorUserId,
        array $existing,
        array $input,
        string $action,
    ): HostMutationResult {
        $domain = (string) $existing['domain'];
        if (array_key_exists('domain', $input)
            && self::normalizeDomain(self::inputString($input, 'domain')) !== $domain) {
            $this->logDecision($action, 'domain_immutable', [
                'domain' => $domain,
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'domain_immutable', $existing, $this->hosts->currentSerial());
        }
        if (array_key_exists('environment', $input)
            && self::inputString($input, 'environment') !== (string) $existing['environment']) {
            $this->logDecision($action, 'environment_immutable', [
                'domain' => $domain,
                'environment' => $existing['environment'],
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'environment_immutable', $existing, $this->hosts->currentSerial());
        }

        [$row, $error] = $this->validate($input, $existing);
        if ($row === null) {
            $this->logDecision($action, (string) $error, [
                'domain' => $domain,
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, (string) $error, $existing, $this->hosts->currentSerial());
        }

        $statusChanged = $row['status'] !== $existing['status'];
        if ($statusChanged && ($row['status_reason'] === null || $row['status_reason'] === '')) {
            $this->logDecision($action, 'status_reason_required', [
                'domain' => $domain,
                'from_status' => $existing['status'],
                'to_status' => $row['status'],
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(false, 'status_reason_required', $existing, $this->hosts->currentSerial());
        }

        $changed = $this->changedFields($existing, $row);
        if ($changed === []) {
            $serial = $this->hosts->currentSerial();
            $this->logDecision($action, 'unchanged', [
                'domain' => $domain,
                'serial' => $serial,
                'actor_uuid' => $actorUserId,
            ]);

            return new HostMutationResult(true, 'unchanged', $existing, $serial);
        }

        $now = $this->now();
        $row['status_changed_at'] = $statusChanged ? $now : $existing['status_changed_at'];
        if (!$statusChanged) {
            $row['status_reason'] = $existing['status_reason'];
        }
        $row['updated_at'] = $now;
        $this->hosts->updateHost((int) $existing['id'], $this->encode($row));
        $serial = $this->hosts->incrementSerial($now);
        $host = $this->decode((array) $this->hosts->findById((int) $existing['id']));
        $this->auditBestEffort($actorUserId, 'host_updated', $domain, [
            'changed_fields' => $changed,
            'from_status' => $existing['status'],
            'to_status' => $row['status'],
            'status_reason' => $row['status_reason'],
            'join_policy' => $row['join_policy'],
            'serial' => $serial,
        ]);
        $this->logDecision($action, 'updated', [
            'domain' => $domain,
            'changed_fields' => $changed,
            'from_status' => $existing['status'],
            'to_status' => $row['status'],
            'serial' => $serial,
            'actor_uuid' => $actorUserId,
        ]);

        return new HostMutationResult(true, 'updated', $host, $serial);
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function changedFields(array $existing, array $row): array
    {
        $changed = [];
        foreach (self::COMPARED_FIELDS as $field) {
            if (($existing[$field] ?? null) !== ($row[$field] ?? null)) {
                $changed[] = $field;
            }
        }
        if (($existing['client_ids'] ?? []) !== ($row['client_ids'] ?? [])) {
            $changed[] = 'client_ids';
        }
        // A new status_reason alongside a status change is part of the
        // transition; a reason-only edit without a transition is a no-op
        // (the recorded reason is preserved in applyUpdate).
        if (in_array('status', $changed, true)
            && ($existing['status_reason'] ?? null) !== ($row['status_reason'] ?? null)) {
            $changed[] = 'status_reason';
        }

        return $changed;
    }

    /**
     * Normalize + validate input into a decoded row shape (client_ids as
     * list). $existing supplies domain/environment on update.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function validate(array $input, ?array $existing): array
    {
        $domain = $existing !== null
            ? (string) $existing['domain']
            : self::normalizeDomain(self::inputString($input, 'domain'));
        if (!self::isValidDomain($domain)) {
            return [null, 'invalid_domain'];
        }

        $displayName = trim(self::inputString($input, 'display_name'));
        if ($displayName === '') {
            return [null, 'display_name_required'];
        }
        if (strlen($displayName) > 255) {
            return [null, 'invalid_display_name'];
        }

        $environment = $existing !== null
            ? (string) $existing['environment']
            : trim(self::inputString($input, 'environment'));
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            return [null, 'invalid_environment'];
        }

        $status = trim(self::inputString($input, 'status'));
        $status = $status === '' ? 'pending' : $status;
        if (!in_array($status, self::STATUSES, true)) {
            return [null, 'invalid_status'];
        }

        $joinPolicy = trim(self::inputString($input, 'join_policy'));
        $joinPolicy = $joinPolicy === '' ? 'approval' : $joinPolicy;
        if (!in_array($joinPolicy, self::JOIN_POLICIES, true)) {
            return [null, 'invalid_join_policy'];
        }

        $row = [
            'domain' => $domain,
            'display_name' => $displayName,
            'environment' => $environment,
            'status' => $status,
            'status_reason' => self::optionalString($input, 'status_reason'),
            'join_policy' => $joinPolicy,
        ];

        foreach (self::OPTIONAL_FIELDS as $field) {
            $value = self::optionalString($input, $field);
            if ($value !== null && strlen($value) > 255) {
                return [null, 'invalid_' . $field];
            }
            if ($value !== null && in_array($field, self::URL_FIELDS, true)
                && !self::isValidEndpointUrl($value)) {
                return [null, 'invalid_' . $field];
            }
            $row[$field] = $value;
        }

        if ($row['matrix_server_name'] !== null
            && !self::isValidServerName(strtolower($row['matrix_server_name']))) {
            return [null, 'invalid_matrix_server_name'];
        }
        if ($row['matrix_server_name'] !== null) {
            $row['matrix_server_name'] = strtolower($row['matrix_server_name']);
        }
        if ($row['admin_contact'] !== null
            && filter_var($row['admin_contact'], FILTER_VALIDATE_EMAIL) === false) {
            return [null, 'invalid_admin_contact'];
        }
        if ($row['status_reason'] !== null && strlen($row['status_reason']) > 255) {
            return [null, 'invalid_status_reason'];
        }

        [$clientIds, $clientError] = self::parseClientIds($input['client_ids'] ?? null);
        if ($clientError !== null) {
            return [null, $clientError];
        }
        $row['client_ids'] = $clientIds;

        return [$row, null];
    }

    private static function isValidEndpointUrl(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return $scheme === 'https' || $scheme === 'http';
    }

    /** Matrix server_name: domain, optionally with an explicit port. */
    private static function isValidServerName(string $value): bool
    {
        if (str_contains($value, ':')) {
            [$host, $port] = explode(':', $value, 2);
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                return false;
            }
            $value = $host;
        }

        return self::isValidDomain($value);
    }

    /**
     * @return array{0: list<string>, 1: string|null}
     */
    private static function parseClientIds(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [[], null];
        }
        $items = is_array($raw)
            ? $raw
            : preg_split('/[\s,]+/', trim((string) $raw), -1, PREG_SPLIT_NO_EMPTY);
        if ($items === false) {
            return [[], 'invalid_client_ids'];
        }
        $ids = [];
        foreach ($items as $item) {
            if (!is_string($item) || preg_match(self::CLIENT_ID_PATTERN, trim($item)) !== 1) {
                return [[], 'invalid_client_ids'];
            }
            $ids[] = trim($item);
        }

        return [array_values(array_unique($ids)), null];
    }

    /** @param array<string, mixed> $input */
    private static function inputString(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $input */
    private static function optionalString(array $input, string $key): ?string
    {
        $value = trim(self::inputString($input, $key));

        return $value === '' ? null : $value;
    }

    /**
     * Decoded row -> storage row (client_ids JSON-encoded).
     *
     * @param array<string, mixed> $row
     * @return array<string, string|null>
     */
    private function encode(array $row): array
    {
        $encoded = [];
        foreach ($row as $key => $value) {
            $encoded[$key] = match (true) {
                $key === 'client_ids' => ($value === [] || $value === null)
                    ? null
                    : (string) json_encode($value),
                $value === null => null,
                default => (string) $value,
            };
        }

        return $encoded;
    }

    /**
     * Storage row -> decoded row (client_ids list, plus client_ids_text
     * for form rendering).
     *
     * @param array<string, string|int|null> $row
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        $decoded = $row;
        $raw = $row['client_ids'] ?? null;
        $ids = [];
        if (is_string($raw) && $raw !== '') {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)) {
                $ids = array_values(array_filter($parsed, 'is_string'));
            }
        }
        $decoded['client_ids'] = $ids;
        $decoded['client_ids_text'] = implode(', ', $ids);

        return $decoded;
    }

    /** @param array<string, mixed> $details */
    private function auditBestEffort(?string $actorUserId, string $action, string $subject, array $details): void
    {
        try {
            $this->hosts->audit($actorUserId, $action, $subject, $details);
        } catch (Throwable $e) {
            $this->logging->audit()->error('host registry audit write failed', [
                'audit_action' => $action,
                'subject' => $subject,
                'exception_class' => $e::class,
            ]);
        }
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $context */
    private function logDecision(string $action, string $outcome, array $context): void
    {
        $this->logging->audit()->info('host registry decision', array_merge(
            ['action' => $action, 'outcome' => $outcome],
            $context,
        ));
    }
}
