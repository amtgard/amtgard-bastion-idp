<?php

declare(strict_types=1);

use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\UsernameClaimRepository;
use Amtgard\IdP\Persistence\Client\Repositories\UsernameClaimRepositoryInterface;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Psr\Container\ContainerInterface;

return [
    UsernameClaimRepositoryInterface::class => function (Database $database) {
        return new UsernameClaimRepository($database);
    },

    UsernameRegistry::class => function (ContainerInterface $container) {
        return new UsernameRegistry(
            $container->get(UsernameClaimRepositoryInterface::class),
            $container->get(IdpLogging::class),
        );
    },
];
