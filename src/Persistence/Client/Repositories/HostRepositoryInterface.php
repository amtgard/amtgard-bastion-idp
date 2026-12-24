<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

use Amtgard\IdP\Services\Host\HostConflict;

/**
 * Storage for the host registry (hosts + host_registry_meta serial
 * singleton) plus the shared registry_audit_log.
 *
 * A row is an associative array with keys: id (int), domain,
 * display_name, community, environment, status, status_reason,
 * status_changed_at, join_policy, flarum_url, matrix_server_name,
 * matrix_homeserver_url, mas_issuer, element_url, admin_contact,
 * client_ids (?string JSON list), signing_key_fingerprint,
 * created_at, updated_at.
 */
interface HostRepositoryInterface
{
    /** @return list<array<string, string|int|null>> */
    public function listHosts(): array;

    /** @return array<string, string|int|null>|null */
    public function findById(int $id): ?array;

    /** @return array<string, string|int|null>|null */
    public function findByDomain(string $domain): ?array;

    /**
     * @param array<string, string|null> $row without id
     * @throws HostConflict on unique-domain conflict
     */
    public function insertHost(array $row): void;

    /** @param array<string, string|null> $row mutable columns incl. updated_at */
    public function updateHost(int $id, array $row): void;

    /** Atomically bump the singleton serial; returns the new value. */
    public function incrementSerial(string $updatedAt): int;

    public function currentSerial(): int;

    /** @param array<string, mixed> $details */
    public function audit(?string $actorUserId, string $action, string $subject, array $details): void;
}
