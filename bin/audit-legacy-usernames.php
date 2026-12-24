#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Read-only audit of legacy users.username values (identity registry
 * design §3.4). Run before the M1 migration on any real database, and
 * after it to verify mirror/registry reconciliation shows zero divergence.
 *
 * Usage: php bin/audit-legacy-usernames.php
 * Connection comes from DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS in the
 * environment or .env, same as phinx.php. Only SELECTs are issued.
 * Output is a JSON report on stdout.
 */

use Amtgard\IdP\Services\Username\LegacyUsernameAudit;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/load-env.php';
idp_load_process_env(dirname(__DIR__));

$host = (string) ($_ENV['DB_HOST'] ?? 'localhost');
$port = (string) ($_ENV['DB_PORT'] ?? '3306');
$name = (string) ($_ENV['DB_NAME'] ?? '');
$user = (string) ($_ENV['DB_USER'] ?? '');
$pass = (string) ($_ENV['DB_PASS'] ?? '');

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name),
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$userRows = $pdo
    ->query('SELECT user_id, username FROM users')
    ->fetchAll(PDO::FETCH_ASSOC);

$claimRows = [];
$claimsTable = $pdo
    ->query("SHOW TABLES LIKE 'username_claims'")
    ->fetchAll(PDO::FETCH_COLUMN);
if ($claimsTable !== []) {
    $claimRows = $pdo
        ->query('SELECT username, user_id, former_user_id, status, source, note, claimed_at, updated_at FROM username_claims')
        ->fetchAll(PDO::FETCH_ASSOC);
}

$report = LegacyUsernameAudit::analyze($userRows, $claimRows);
$report['username_claims_table_present'] = $claimsTable !== [];

fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT) . PHP_EOL);
