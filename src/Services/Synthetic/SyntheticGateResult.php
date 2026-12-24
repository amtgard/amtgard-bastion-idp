<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

/**
 * Outcome of a headless synthetic gate run (design §7). $checks is
 * the operator-facing evidence (which interstitials were hit, the
 * registry serial, the asserted username); it never contains the
 * password, client secret, authorization code, or tokens.
 */
final class SyntheticGateResult
{
    /** @param array<string, string|int|bool> $checks */
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly array $checks = [],
    ) {
    }
}
