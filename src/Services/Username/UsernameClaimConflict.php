<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

use RuntimeException;

/**
 * The username_claims primary key or the unique user_id index rejected an
 * insert: the name (or the user's one claimed name) was taken concurrently.
 * This is the race-safe step of a claim, not a server error.
 */
final class UsernameClaimConflict extends RuntimeException
{
}
