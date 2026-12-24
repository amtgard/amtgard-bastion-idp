#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Idempotent host seed (identity registry design §4.2): upsert by domain
 * with operator-confirmed values supplied at run time — domains and
 * endpoints are never hardcoded in a migration or in this script.
 * Re-running with identical values is a no-op (no serial bump, no audit
 * row); a status change in the seed must carry its own status_reason.
 *
 * Usage:
 *   php bin/seed-hosts.php hosts.json
 *   php bin/seed-hosts.php -            (read JSON from stdin)
 *
 * Input is a JSON list of host entries (or {"hosts": [...]}), e.g. the
 * staging entries an operator confirms at gamma deploy time (M8):
 *   [
 *     {"domain": "rhorho-staging.example.org", "display_name": "Rhorho (staging)",
 *      "environment": "staging", "status": "pending",
 *      "status_reason": "seeded pending federation review",
 *      "join_policy": "approval", "admin_contact": "admin@example.org",
 *      "flarum_url": "https://rhorho-staging.example.org",
 *      "matrix_server_name": "matrix-staging.example.org",
 *      "matrix_homeserver_url": "https://matrix-staging.example.org",
 *      "mas_issuer": "https://mas-staging.example.org",
 *      "element_url": "https://element-staging.example.org",
 *      "client_ids": ["rhorho_flarum_staging", "rhorho_mas_staging"]},
 *     {"domain": "swordknight-staging.example.org", "display_name": "SwordKnight (staging)",
 *      "environment": "staging", "status": "active",
 *      "status_reason": "seeded active by operator",
 *      "join_policy": "approval", "admin_contact": "admin@example.org"}
 *   ]
 *
 * Output is one JSON result per entry plus a summary line. Exit code is
 * non-zero if any entry was rejected. Connection comes from the app
 * container (DB_* env / .env), same as the web process.
 */

use Amtgard\IdP\Services\Host\HostRegistry;

$container = require __DIR__ . '/../config/bootstrap.php';

$path = $argv[1] ?? '';
if ($path === '') {
    fwrite(STDERR, "usage: php bin/seed-hosts.php <hosts.json|->\n");
    exit(2);
}

$raw = $path === '-' ? stream_get_contents(STDIN) : file_get_contents($path);
if ($raw === false || trim($raw) === '') {
    fwrite(STDERR, "seed input is empty or unreadable: {$path}\n");
    exit(2);
}

$decoded = json_decode($raw, true);
$entries = is_array($decoded) && isset($decoded['hosts']) && is_array($decoded['hosts'])
    ? $decoded['hosts']
    : $decoded;
if (!is_array($entries) || !array_is_list($entries)) {
    fwrite(STDERR, "seed input must be a JSON list of host entries\n");
    exit(2);
}

/** @var HostRegistry $registry */
$registry = $container->get(HostRegistry::class);

$failures = 0;
foreach ($entries as $entry) {
    if (!is_array($entry)) {
        $failures++;
        fwrite(STDOUT, json_encode(['ok' => false, 'reason' => 'invalid_entry']) . PHP_EOL);
        continue;
    }
    $result = $registry->upsertSeed(null, $entry);
    if (!$result->ok) {
        $failures++;
    }
    fwrite(STDOUT, json_encode([
        'ok' => $result->ok,
        'reason' => $result->reason,
        'domain' => $result->host['domain'] ?? ($entry['domain'] ?? null),
        'status' => $result->host['status'] ?? null,
        'serial' => $result->serial,
    ]) . PHP_EOL);
}

fwrite(STDOUT, json_encode([
    'summary' => true,
    'entries' => count($entries),
    'failures' => $failures,
    'serial' => $registry->currentSerial(),
]) . PHP_EOL);

exit($failures === 0 ? 0 : 1);
