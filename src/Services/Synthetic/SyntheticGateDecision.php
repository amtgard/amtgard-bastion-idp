<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

/**
 * Outcome of a synthetic seed/gate environment check (design §7).
 * $reason is a stable machine code: allowed, seed_flag_missing,
 * issuer_missing, issuer_invalid, prod_issuer_forbidden,
 * issuer_not_allowlisted, issuer_scheme_forbidden.
 */
final class SyntheticGateDecision
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?string $host,
    ) {
    }
}
