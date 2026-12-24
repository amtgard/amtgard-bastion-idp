<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use RuntimeException;

/** Unique-domain conflict on host insert (race-safe step of create). */
final class HostConflict extends RuntimeException
{
}
