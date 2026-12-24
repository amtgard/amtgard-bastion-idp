<?php

declare(strict_types=1);

use Amtgard\IdP\Middleware\ManagementMiddleware;
use Amtgard\IdP\Utility\AppleLoginFeature;
use Amtgard\IdP\Utility\AuthorizedClients;
use Amtgard\IdP\Utility\BuildInfo;
use Amtgard\EnvironmentLoader\EnvironmentLoader;
use Amtgard\IdP\Utility\Constants;
use Amtgard\IdP\Utility\Security\CsrfTokenManager;
use Amtgard\IdP\Utility\Security\CurrentUserResolver;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use Amtgard\IdP\Persistence\Client\Repositories\UserRepository;
use Amtgard\IdP\Models\Orn\IdpFormat;
use Amtgard\IdP\Utility\Log\IdpLogging;
use Amtgard\IdP\Utility\Log\IdpLoggingRuntime;
use Amtgard\IdP\Utility\Log\LogChannelFactory;
use Amtgard\IdP\Utility\Log\LogRootBootGuard;
use Amtgard\IdP\Utility\Log\Sqlite\LogPathResolver;
use Amtgard\IdP\Utility\Log\Sqlite\SqliteLogQuery;
use Amtgard\IdP\Utility\Log\Sqlite\SqliteLogSchema;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

define('PROD', 'PROD');
define('INTEG', 'DEV_INTEG');

$environment = $_ENV['ENVIRONMENT'] ?? PROD;
$containerDir = __DIR__ . '/container';

$envLoad = EnvironmentLoader::builder()
    ->build()
    ->defaultPath(PROD, $containerDir)
    ->defaultPath(INTEG, $containerDir . '/integ');

$envLoad->register('persistence')
    ->withEnvironment(PROD, 'persistence.php', EnvironmentLoader::DEFAULT);
$envLoad->register('sessions-redis')
    ->withEnvironment(PROD, 'sessions-redis.php', EnvironmentLoader::DEFAULT);
$envLoad->register('oauth-server')
    ->withEnvironment(PROD, 'oauth-server.php', EnvironmentLoader::DEFAULT);
$envLoad->register('resources')
    ->withEnvironment(PROD, 'resources.php', EnvironmentLoader::DEFAULT);
$envLoad->register('auth-providers')
    ->withEnvironment(PROD, 'auth-providers.php', EnvironmentLoader::DEFAULT)
    ->withEnvironment(INTEG, 'auth-providers.php');
$envLoad->register('ork')
    ->withEnvironment(PROD, 'ork.php', EnvironmentLoader::DEFAULT)
    ->withEnvironment(INTEG, 'ork.php');
$envLoad->register('mailbox')
    ->withEnvironment(PROD, 'mailbox.php', EnvironmentLoader::DEFAULT)
    ->withEnvironment(INTEG, 'mailbox.php');
$envLoad->register('username-registry')
    ->withEnvironment(PROD, 'username-registry.php', EnvironmentLoader::DEFAULT);
$envLoad->register('host-registry')
    ->withEnvironment(PROD, 'host-registry.php', EnvironmentLoader::DEFAULT);
$envLoad->register('synthetic')
    ->withEnvironment(PROD, 'synthetic.php', EnvironmentLoader::DEFAULT);

return array_merge(
    require $envLoad->emit('persistence', $environment),
    require $envLoad->emit('sessions-redis', $environment),
    require $envLoad->emit('oauth-server', $environment),
    require $envLoad->emit('resources', $environment),
    require $envLoad->emit('mailbox', $environment),
    require $envLoad->emit('auth-providers', $environment),
    require $envLoad->emit('ork', $environment),
    require $envLoad->emit('username-registry', $environment),
    require $envLoad->emit('host-registry', $environment),
    require $envLoad->emit('synthetic', $environment),
    [
        LogPathResolver::class => function () {
            return LogPathResolver::fromEnv(dirname(__DIR__));
        },

        LogChannelFactory::class => function (ContainerInterface $container) {
            $logDir = __DIR__ . '/../logs';
            if (! is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }

            $debug = ($_ENV['APP_DEBUG'] ?? 'false') === 'true';
            $traceLevel = $debug ? Level::Debug : Level::Notice;
            $configuredLevel = trim((string) ($_ENV['LOG_TRACE_LEVEL'] ?? ''));
            if ($configuredLevel !== '') {
                try {
                    $traceLevel = Level::fromName(strtoupper($configuredLevel));
                } catch (\UnhandledMatchError) {
                }
            }

            $spoolEnabled = (($_ENV['LOG_SPOOL_ENABLED'] ?? 'true') === 'true');
            $stderrEnabled = (($_ENV['LOG_STDERR_ENABLED'] ?? 'true') === 'true');

            return new LogChannelFactory(
                $container->get(LogPathResolver::class),
                $traceLevel,
                $spoolEnabled,
                $stderrEnabled,
                $logDir . '/app.log',
            );
        },

        IdpLogging::class => function (ContainerInterface $container) {
            $logging = new IdpLogging($container->get(LogChannelFactory::class));
            IdpLoggingRuntime::bind($logging);
            LogRootBootGuard::verify($container->get(LogPathResolver::class), $logging);
            IdpFormat::announceLogReaderResources($logging);

            return $logging;
        },

        SqliteLogQuery::class => function (ContainerInterface $container) {
            return new SqliteLogQuery(
                $container->get(LogPathResolver::class),
                new SqliteLogSchema(),
            );
        },

        LoggerInterface::class => function (ContainerInterface $container) {
            return $container->get(IdpLogging::class)->app();
        },

        ManagementMiddleware::class => function (ContainerInterface $container) {
            return new ManagementMiddleware($container->get(IdpLogging::class));
        },

        CurrentUserResolverInterface::class => function (ContainerInterface $container) {
            return CurrentUserResolver::builder()
                ->userRepository($container->get(UserRepository::class))
                ->idpLogging($container->get(IdpLogging::class))
                ->build();
        },

        TwigEnvironment::class => function (ContainerInterface $container) {
            $loader = new FilesystemLoader(__DIR__ . '/../templates');
            $twig = new TwigEnvironment($loader, [
                'cache' => __DIR__ . '/../cache/twig',
                'auto_reload' => true,
            ]);
            $twig->addFunction(new TwigFunction('csrf_token', fn () => CsrfTokenManager::getOrCreate()));
            $twig->addGlobal('appleLoginEnabled', AppleLoginFeature::isEnabled());
            $twig->addGlobal('appVersion', BuildInfo::getVersion());
            return $twig;
        },

        AuthorizedClients::class => function (ContainerInterface $container) {
            return AuthorizedClients::builder()
                ->clientIds([Constants::$AMTGARD_IDP_CLIENT_ID])
                ->build();
        },
    ],
);
