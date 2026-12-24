<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

/**
 * Outcome of a host create / update / seed-upsert.
 *
 * $reason is a stable machine code the controllers map to banners:
 * created, updated, unchanged, domain_taken, not_found, invalid_domain,
 * display_name_required, invalid_environment, invalid_status,
 * invalid_join_policy, invalid_<field> for endpoint/contact/client_ids,
 * domain_immutable, environment_immutable, status_reason_required.
 * $serial is the registry serial after the operation (unchanged on
 * no-op and on rejection, when known).
 */
final class HostMutationResult
{
    /** @param array<string, mixed>|null $host decoded host row */
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?array $host,
        public readonly ?int $serial,
    ) {
    }
}
