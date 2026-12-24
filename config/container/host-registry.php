<?php

declare(strict_types=1);

use Amtgard\ActiveRecordOrm\Repository\Database;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepository;
use Amtgard\IdP\Persistence\Client\Repositories\HostRepositoryInterface;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepository;
use Amtgard\IdP\Persistence\Client\Repositories\PrimaryHomeRepositoryInterface;
use Amtgard\IdP\Controllers\Resource\PrimaryHomeController;
use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Amtgard\IdP\Controllers\HostRegistryDocumentController;
use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Services\Host\HostRegistryDocument;
use Amtgard\IdP\Services\Host\HostRegistryDocumentVerifier;
use Lcobucci\JWT\Signer;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Psr\Container\ContainerInterface;

return [
    HostRepositoryInterface::class => function (Database $database) {
        return new HostRepository($database);
    },

    PrimaryHomeRepositoryInterface::class => function (Database $database) {
        return new PrimaryHomeRepository($database);
    },

    // Primary-home preference (M6, design §5): routing only, claim
    // emitted only when public and the host is active.
    PrimaryHome::class => function (ContainerInterface $container) {
        return new PrimaryHome(
            $container->get(PrimaryHomeRepositoryInterface::class),
            $container->get(HostRepositoryInterface::class),
            $container->get(IdpLogging::class),
        );
    },

    PrimaryHomeController::class => function (ContainerInterface $container) {
        return new PrimaryHomeController(
            $container->get(CurrentUserResolverInterface::class),
            $container->get(PrimaryHome::class),
            $container->get(IdpLogging::class),
        );
    },

    HostRegistry::class => function (ContainerInterface $container) {
        return new HostRegistry(
            $container->get(HostRepositoryInterface::class),
            $container->get(IdpLogging::class),
        );
    },

    // Signed registry document (M5, design §4.3): reuses the existing
    // IDP signing path — container-bound Signer (ES256) plus the
    // OAUTH_PRIVATE_KEY/OAUTH_PUBLIC_KEY pair read at build time, kid
    // from JwksFactory, exactly as AmtgardIdpJwt mints tokens.
    HostRegistryDocument::class => function (ContainerInterface $container) {
        return new HostRegistryDocument(
            $container->get(HostRegistry::class),
            $container->get(IdpLogging::class),
            $container->get(Signer::class),
            (string) ($_ENV['APP_URL'] ?? ''),
        );
    },

    HostRegistryDocumentVerifier::class => function (ContainerInterface $container) {
        return new HostRegistryDocumentVerifier(
            $container->get(IdpLogging::class),
        );
    },

    HostRegistryDocumentController::class => function (ContainerInterface $container) {
        return new HostRegistryDocumentController(
            $container->get(HostRegistryDocument::class),
            $container->get(IdpLogging::class),
        );
    },
];
