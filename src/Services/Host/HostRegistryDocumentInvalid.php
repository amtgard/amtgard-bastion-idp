<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Host;

use RuntimeException;

/**
 * A signed host-registry document failed verification. $reason is a
 * stable machine-readable code (see HostRegistryDocumentVerifier);
 * consumers must fail closed on any of them and keep their last
 * verified allowlist.
 */
final class HostRegistryDocumentInvalid extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Invalid host registry document: ' . $reason);
    }
}
