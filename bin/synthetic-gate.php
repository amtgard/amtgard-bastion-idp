#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Headless synthetic gate (identity registry design §7, M7).
 *
 * Drives the real flow with the seeded synthetic account against a
 * base URL: discovery/JWKS, signed registry document verification,
 * local login, authorize (claim gate first run if unclaimed,
 * approve unless consent is recorded), token, id_token signature +
 * preferred_username via JWKS, userinfo. The target must be
 * allowlisted (idp-dev.amtgard.com or localhost) — never prod.
 *
 * Usage:
 *   IDP_SYNTHETIC_PASSWORD=... IDP_SYNTHETIC_CLIENT_SECRET=... \
 *   php bin/synthetic-gate.php [base-url]
 *
 * Base URL defaults to IDP_SYNTHETIC_BASE_URL, then APP_URL. The
 * IDP_SYNTHETIC_* overrides must match the seed run. Output is one
 * JSON line of checks; exit code is non-zero on failure. Secrets,
 * codes, and tokens are never printed.
 */

use Amtgard\IdP\Services\Synthetic\SyntheticGateRunner;
use Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig;

$container = require __DIR__ . '/../config/bootstrap.php';

$env = [];
foreach ([
    'IDP_SYNTHETIC_USERNAME', 'IDP_SYNTHETIC_EMAIL', 'IDP_SYNTHETIC_PASSWORD',
    'IDP_SYNTHETIC_CLIENT_ID', 'IDP_SYNTHETIC_CLIENT_SECRET',
    'IDP_SYNTHETIC_REDIRECT_URI', 'IDP_SYNTHETIC_BASE_URL', 'APP_URL',
] as $key) {
    $value = $_ENV[$key] ?? getenv($key);
    $env[$key] = is_string($value) ? $value : null;
}

$baseUrl = trim((string) ($argv[1] ?? ''));
if ($baseUrl === '') {
    $baseUrl = trim((string) ($env['IDP_SYNTHETIC_BASE_URL'] ?? ''));
}
if ($baseUrl === '') {
    $baseUrl = trim((string) ($env['APP_URL'] ?? ''));
}

/** @var SyntheticGateRunner $runner */
$runner = $container->get(SyntheticGateRunner::class);
$result = $runner->run($baseUrl, SyntheticSeedConfig::fromEnv($env, $baseUrl));

fwrite(STDOUT, json_encode(array_merge(
    ['ok' => $result->ok, 'reason' => $result->reason],
    $result->checks,
)) . PHP_EOL);

exit($result->ok ? 0 : 1);
