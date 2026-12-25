<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

/**
 * Outcome of a claim / admin rename / reserve / release operation.
 *
 * $reason is a stable machine code the controllers map to banners:
 * claimed, already_claimed, invalid, unavailable, mirror_failed,
 * renamed, reserved, released, note_required, not_claimed, same_name,
 * not_found, not_reserved, rename_failed.
 */
final class UsernameClaimResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $reason,
        public readonly ?string $username,
    ) {
    }
}
