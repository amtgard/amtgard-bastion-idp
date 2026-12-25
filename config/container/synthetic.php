<?php

declare(strict_types=1);

use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\SyntheticSeedStore;
use Amtgard\IdP\Persistence\Client\Repositories\SyntheticSeedStoreInterface;
use Amtgard\IdP\Persistence\Client\Repositories\UserLoginRepository;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Persistence\Server\Repositories\ClientRepository;
use Amtgard\IdP\Services\Host\HostRegistryDocumentVerifier;
use Amtgard\IdP\Services\Synthetic\SyntheticAccountSeeder;
use Amtgard\IdP\Services\Synthetic\SyntheticEnvironmentGate;
use Amtgard\IdP\Services\Synthetic\SyntheticGateRunner;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Psr\Container\ContainerInterface;

return [
    // Synthetic account + headless gate (M7, design §7): CLI-only
    // seed/gate tooling, fail-closed on flag + issuer allowlist.
    // No HTTP route resolves these services.
    SyntheticEnvironmentGate::class => function (ContainerInterface $container) {
        return new SyntheticEnvironmentGate($container->get(IdpLogging::class));
    },

    SyntheticSeedStoreInterface::class => function (ContainerInterface $container) {
        return new SyntheticSeedStore(
            $container->get(UserRepository::class),
            $container->get(UserLoginRepository::class),
            $container->get(ClientRepository::class),
            $container->get(Database::class),
        );
    },

    SyntheticAccountSeeder::class => function (ContainerInterface $container) {
        return new SyntheticAccountSeeder(
            $container->get(SyntheticSeedStoreInterface::class),
            $container->get(UsernameRegistry::class),
            $container->get(SyntheticEnvironmentGate::class),
            $container->get(IdpLogging::class),
        );
    },

    SyntheticGateRunner::class => function (ContainerInterface $container) {
        return new SyntheticGateRunner(
            $container->get(SyntheticEnvironmentGate::class),
            $container->get(HostRegistryDocumentVerifier::class),
            $container->get(IdpLogging::class),
        );
    },
];
