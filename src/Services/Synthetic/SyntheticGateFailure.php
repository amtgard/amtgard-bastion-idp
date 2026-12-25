<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Synthetic;

use RuntimeException;

/** Internal control-flow failure carrying the stable gate reason code. */
final class SyntheticGateFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
