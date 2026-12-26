#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Reconciliation job/check for the denormalized user_search_index.
 * Triggers keep the index consistent with users / username_claims /
 * hosts; this verifies that and can repair drift by rebuilding the
 * projection (it is fully regenerable).
 *
 * Usage:
 *   php bin/reconcile-user-search-index.php [--check|--fix]
 * --check (default): JSON drift report, exit 1 when drifted.
 * --fix: rebuild, re-check, exit 0 only when clean afterwards.
 * Connection from DB_* env/.env, same as phinx.php. Schedule
 * --check periodically (cron/systemd timer); alert on exit 1.
 * Email values are compared internally and never printed.
 */

use Amtgard\IdP\Services\Username\UserSearchIndexReconciler;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/load-env.php';
idp_load_process_env(dirname(__DIR__));

$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--fix'], true)) {
    fwrite(STDERR, "usage: reconcile-user-search-index.php [--check|--fix]\n");
    exit(2);
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        (string) ($_ENV['DB_HOST'] ?? 'localhost'),
        (string) ($_ENV['DB_PORT'] ?? '3306'),
        (string) ($_ENV['DB_NAME'] ?? ''),
    ),
    (string) ($_ENV['DB_USER'] ?? ''),
    (string) ($_ENV['DB_PASS'] ?? ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$check = static function () use ($pdo): array {
    $expected = $pdo->query(UserSearchIndexReconciler::EXPECTED_SQL)
        ->fetchAll(PDO::FETCH_ASSOC);
    $actual = $pdo->query(UserSearchIndexReconciler::INDEX_SQL)
        ->fetchAll(PDO::FETCH_ASSOC);

    return [count($expected), UserSearchIndexReconciler::analyze($expected, $actual)];
};

[$expectedCount, $drift] = $check();
$fixed = false;
if ($mode === '--fix' && !UserSearchIndexReconciler::isClean($drift)) {
    $pdo->beginTransaction();
    try {
        foreach (UserSearchIndexReconciler::REBUILD_SQL as $sql) {
            $pdo->exec($sql);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $fixed = true;
    [$expectedCount, $drift] = $check();
}

$clean = UserSearchIndexReconciler::isClean($drift);
fwrite(STDOUT, json_encode([
    'clean' => $clean,
    'fixed' => $fixed,
    'expected_rows' => $expectedCount,
    'missing' => $drift['missing'],
    'extra' => $drift['extra'],
    'stale' => $drift['stale'],
], JSON_PRETTY_PRINT) . PHP_EOL);
exit($clean ? 0 : 1);
