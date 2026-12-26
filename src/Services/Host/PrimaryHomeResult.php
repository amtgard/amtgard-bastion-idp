<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

/**
 * Outcome of a primary-home preference update. Reason is one of
 * updated|cleared|unchanged on success, or
 * host_not_found|host_not_active on rejection. Primary home is
 * always public when set, so there is no visibility field.
 */
final class PrimaryHomeResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?int $primaryHostId,
    ) {
    }
}
