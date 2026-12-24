#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Synthetic account seed (identity registry design §7, M7).
 *
 * Fail-closed: refuses unless IDP_SYNTHETIC_SEED=1 AND the APP_URL
 * issuer host is allowlisted (idp-dev.amtgard.com or localhost) AND
 * is not the prod issuer. The refusal happens before the container
 * (and any DB connection) is bootstrapped; the seeder re-checks
 * with logging. There is no test-login endpoint — this seeds an
 * ordinary local-password user, its synthetic username claim, and
 * a dedicated is_dev client with requires_username_claim.
 *
 * Usage (gamma / integ stack):
 *   IDP_SYNTHETIC_SEED=1 \
 *   IDP_SYNTHETIC_PASSWORD=... IDP_SYNTHETIC_CLIENT_SECRET=... \
 *   php bin/seed-synthetic.php
 *
 * Password/secret come from env/vault only, never committed.
 * Re-running with new values rotates them; unchanged is a no-op.
 * Optional overrides: IDP_SYNTHETIC_USERNAME, IDP_SYNTHETIC_EMAIL
 * (must stay @example.invalid), IDP_SYNTHETIC_CLIENT_ID,
 * IDP_SYNTHETIC_REDIRECT_URI. Output is one JSON line; exit code
 * is non-zero on refusal/failure. Secrets are never printed.
 */

use Amtgard\IdP\Services\Synthetic\SyntheticAccountSeeder;
use Amtgard\IdP\Services\Synthetic\SyntheticEnvironmentGate;
use Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/load-env.php';
idp_load_process_env(dirname(__DIR__));

$env = [];
foreach ([
    'IDP_SYNTHETIC_SEED', 'IDP_SYNTHETIC_USERNAME', 'IDP_SYNTHETIC_EMAIL',
    'IDP_SYNTHETIC_PASSWORD', 'IDP_SYNTHETIC_CLIENT_ID',
    'IDP_SYNTHETIC_CLIENT_SECRET', 'IDP_SYNTHETIC_REDIRECT_URI', 'APP_URL',
] as $key) {
    $value = $_ENV[$key] ?? getenv($key);
    $env[$key] = is_string($value) ? $value : null;
}

// Refuse before bootstrapping anything that could touch the DB.
$decision = (new SyntheticEnvironmentGate())->seedDecision(
    $env['IDP_SYNTHETIC_SEED'],
    $env['APP_URL'],
);
if (!$decision->ok) {
    fwrite(STDOUT, json_encode([
        'ok' => false,
        'reason' => $decision->reason,
        'host' => $decision->host,
    ]) . PHP_EOL);
    exit(1);
}

$container = require __DIR__ . '/../config/bootstrap.php';

/** @var SyntheticAccountSeeder $seeder */
$seeder = $container->get(SyntheticAccountSeeder::class);
$result = $seeder->seed(
    SyntheticSeedConfig::fromEnv($env, (string) $env['APP_URL']),
    $env['IDP_SYNTHETIC_SEED'],
    $env['APP_URL'],
);

fwrite(STDOUT, json_encode(array_merge(
    ['ok' => $result->ok, 'reason' => $result->reason],
    $result->details,
)) . PHP_EOL);

exit($result->ok ? 0 : 1);
