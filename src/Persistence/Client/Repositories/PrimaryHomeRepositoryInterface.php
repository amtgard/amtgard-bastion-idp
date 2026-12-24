<?php

declare(strict_types=1);

namespace Amtgard\IdP\Persistence\Client\Repositories;

/**
 * Storage for the primary-home preference on users (design §5):
 * primary_host_id (nullable FK to hosts.id, ON DELETE SET NULL) plus
 * primary_home_visibility (private|public, default private).
 *
 * A preference row is an associative array with keys:
 * primary_host_id (?int), primary_home_visibility (string), and the
 * joined host's host_id (?int), domain (?string), display_name
 * (?string), environment (?string), status (?string) — host keys are
 * null when no host is selected (or the host row was deleted and the
 * FK set the preference null).
 */
interface PrimaryHomeRepositoryInterface
{
    /** @return array<string, string|int|null>|null null when the user does not exist */
    public function preferenceForUser(string $userUuid): ?array;

    public function updatePreference(string $userUuid, ?int $primaryHostId, string $visibility): void;
}
