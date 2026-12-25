<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

/**
 * Outcome of a synthetic seed run (design §7). On success $details
 * reports what changed (user/password/claim/client states) for the
 * operator; it never contains the password or client secret.
 */
final class SyntheticSeedResult
{
    /** @param array<string, string|bool|null> $details */
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly array $details = [],
    ) {
    }
}
