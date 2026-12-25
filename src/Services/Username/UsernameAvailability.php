<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

/**
 * Availability answer for a candidate canonical username.
 *
 * $reason is one of ok|invalid|unavailable. Claimed, reserved, and
 * tombstoned names all collapse into unavailable for non-admins so the
 * endpoint is not an existence/status oracle (identity registry design §3.2).
 */
final class UsernameAvailability
{
    public function __construct(
        public readonly bool $available,
        public readonly string $reason,
        public readonly string $username,
    ) {
    }
}
