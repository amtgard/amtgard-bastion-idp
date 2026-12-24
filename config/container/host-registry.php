<?php

declare(strict_types=1);

use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepository;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Psr\Container\ContainerInterface;

return [
    HostRepositoryInterface::class => function (Database $database) {
        return new HostRepository($database);
    },

    HostRegistry::class => function (ContainerInterface $container) {
        return new HostRegistry(
            $container->get(HostRepositoryInterface::class),
            $container->get(IdpLogging::class),
        );
    },
];
