<?php

declare(strict_types=1);

use Amtgard\IAM\Catalog\ServiceCatalog;
use Amtgard\ActiveRecordOrm\EntityManager;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Services\RegistrationService;
use Amtgard\IdP\Tests\Integration\IntegFixtures;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

integApplyCliEnvironment();

$container = require dirname(__DIR__, 2) . '/config/bootstrap.php';
integApplyCliEnvironment();

if ((getenv('ENVIRONMENT') ?: '') !== 'DEV_INTEG') {
    fwrite(STDERR, "seed.php requires ENVIRONMENT=DEV_INTEG\n");
    exit(1);
}

$pdo = integPdo();
purgeFixtures($pdo);

/** @var RegistrationService $registration */
$registration = $container->get(RegistrationService::class);

$registration->register('Integ', 'Player', IntegFixtures::PLAYER_EMAIL, IntegFixtures::PASSWORD);
$admin = $registration->register('Integ', 'Admin', IntegFixtures::ADMIN_EMAIL, IntegFixtures::PASSWORD);

seedAdminClaim(
    $pdo,
    (int) $admin['user']->getId(),
    (int) $admin['user']->getId(),
);

$client = Client::builder()
    ->identifier(IntegFixtures::CONFIDENTIAL_CLIENT_ID)
    ->clientSecret(IntegFixtures::CONFIDENTIAL_CLIENT_SECRET)
    ->name('Integration confidential client')
    ->redirectUri(IntegFixtures::CONFIDENTIAL_REDIRECT_URI)
    ->isConfidential(true)
    ->isDev(true)
    ->iamService('IntegApp')
    ->iamServiceFormat(null)
    ->build();

EntityManager::getManager()->persist($client);

$noIamClient = Client::builder()
    ->identifier(IntegFixtures::NO_IAM_CLIENT_ID)
    ->clientSecret(IntegFixtures::NO_IAM_CLIENT_SECRET)
    ->name('Integration client without IAM namespace')
    ->redirectUri('http://localhost:37080/integ/no-iam/callback')
    ->isConfidential(true)
    ->isDev(true)
    ->iamService(null)
    ->iamServiceFormat(null)
    ->build();

EntityManager::getManager()->persist($noIamClient);

$peerIamClient = Client::builder()
    ->identifier(IntegFixtures::PEER_IAM_CLIENT_ID)
    ->clientSecret(IntegFixtures::PEER_IAM_CLIENT_SECRET)
    ->name('Integration peer IAM client')
    ->redirectUri(IntegFixtures::PEER_IAM_REDIRECT_URI)
    ->isConfidential(true)
    ->isDev(true)
    ->iamService(IntegFixtures::PEER_IAM_SERVICE)
    ->iamServiceFormat(null)
    ->build();

EntityManager::getManager()->persist($peerIamClient);

$gatedClient = Client::builder()
    ->identifier(IntegFixtures::GATED_CLIENT_ID)
    ->clientSecret(IntegFixtures::GATED_CLIENT_SECRET)
    ->name('Integration gated client (requires username claim)')
    ->redirectUri(IntegFixtures::GATED_REDIRECT_URI)
    ->isConfidential(true)
    ->isDev(true)
    ->requiresUsernameClaim(true)
    ->iamService(null)
    ->iamServiceFormat(null)
    ->build();

EntityManager::getManager()->persist($gatedClient);

fwrite(STDOUT, "Integ fixtures seeded (schema {$_ENV['DB_NAME']}).\n");

function integApplyCliEnvironment(): void
{
    integForceEnv('ENVIRONMENT', 'DEV_INTEG');
    integApplyEnvDefault('DB_HOST', 'amtgard-idp-db-integ');
    integApplyEnvDefault('DB_NAME', 'idp');
}

function integForceEnv(string $key, string $value): void
{
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

function integApplyEnvDefault(string $key, string $default): void
{
    $existing = getenv($key);
    if ($existing !== false && $existing !== '') {
        return;
    }

    putenv("{$key}={$default}");
    $_ENV[$key] = $default;
    $_SERVER[$key] = $default;
}

function integEnvString(string $key, string $default): string
{
    $fromEnv = getenv($key);
    if ($fromEnv !== false && $fromEnv !== '') {
        return $fromEnv;
    }

    if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }

    return $default;
}

function integPdo(): PDO
{
    $host = integEnvString('DB_HOST', 'localhost');
    $port = integEnvString('DB_PORT', '3306');
    $name = integEnvString('DB_NAME', '');
    $user = integEnvString('DB_USER', '');
    $pass = integEnvString('DB_PASS', '');

    return new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name),
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function purgeFixtures(PDO $pdo): void
{
    $pdo->exec('DELETE FROM mailbox_challenges');
    purgeUsernameRegistry($pdo);
    purgeHostRegistry($pdo);
    purgeIntegClientAuthorizations($pdo);
    purgeEphemeralIntegUsers($pdo);

    $emails = [
        IntegFixtures::PLAYER_EMAIL,
        IntegFixtures::ADMIN_EMAIL,
        IntegFixtures::APPLE_EMAIL,
        // M7 synthetic seed/gate fixtures (bin/seed-synthetic.php).
        \Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig::DEFAULT_EMAIL,
    ];
    $userUuids = userUuidsForEmails($pdo, $emails);
    if ($userUuids !== []) {
        purgeAuthorizationsForUserIdentifiers($pdo, $userUuids);
    }

    $ids = userIdsForEmails($pdo, $emails);
    if ($ids !== []) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM user_policy_claims WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM user_logins WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    }

    $clientIds = [
        IntegFixtures::CONFIDENTIAL_CLIENT_ID,
        IntegFixtures::NO_IAM_CLIENT_ID,
        IntegFixtures::PEER_IAM_CLIENT_ID,
        IntegFixtures::GATED_CLIENT_ID,
        IntegFixtures::UI_CREATED_CLIENT_ID,
        IntegFixtures::PLAYER_OPERATOR_CLIENT_ID,
        \Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig::DEFAULT_CLIENT_ID,
    ];
    foreach ($clientIds as $clientIdentifier) {
        purgeClientByIdentifier($pdo, $clientIdentifier);
    }
}

/** Remove integ-created accounts so type-ahead search stays deterministic. */
function purgeEphemeralIntegUsers(PDO $pdo): void
{
    $stmt = $pdo->query("SELECT id, user_id FROM users WHERE email LIKE 'integ-%@example.com'");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows !== []) {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $uuids = array_map(static fn (array $row): string => (string) $row['user_id'], $rows);
        $in = implode(',', $ids);
        purgeAuthorizationsForUserIdentifiers($pdo, $uuids);
        $pdo->exec("DELETE FROM user_ork_profiles WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM user_policy_claims WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM user_logins WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    }

    $pdo->exec('DELETE FROM link_token_jti');
}

function purgeClientByIdentifier(PDO $pdo, string $clientIdentifier): void
{
    $stmt = $pdo->prepare('SELECT id FROM clients WHERE client_id = ?');
    $stmt->execute([$clientIdentifier]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === []) {
        return;
    }
    $in = implode(',', $ids);
    $pdo->exec("DELETE FROM client_access WHERE client_id IN ($in)");
    $pdo->exec("DELETE FROM clients WHERE id IN ($in)");
}

function purgeIntegClientAuthorizations(PDO $pdo): void
{
    $stmt = $pdo->prepare('SELECT id FROM clients WHERE client_id = ?');
    $stmt->execute([IntegFixtures::CONFIDENTIAL_CLIENT_ID]);
    $clientIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if ($clientIds === []) {
        return;
    }
    $in = implode(',', $clientIds);
    $pdo->exec("DELETE FROM user_client_authorizations WHERE client_id IN ($in)");
}

/** @param list<string> $userIdentifiers */
function purgeAuthorizationsForUserIdentifiers(PDO $pdo, array $userIdentifiers): void
{
    if ($userIdentifiers === []) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($userIdentifiers), '?'));
    $stmt = $pdo->prepare("DELETE FROM user_client_authorizations WHERE user_identifier IN ($placeholders)");
    $stmt->execute($userIdentifiers);
}

/** @param list<string> $emails */
function userUuidsForEmails(PDO $pdo, array $emails): array
{
    if ($emails === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($emails), '?'));
    $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email IN ($placeholders)");
    $stmt->execute($emails);

    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** @param list<string> $emails */
function userIdsForEmails(PDO $pdo, array $emails): array
{
    if ($emails === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($emails), '?'));
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email IN ($placeholders)");
    $stmt->execute($emails);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function seedAdminClaim(PDO $pdo, int $userDbId, int $updatedByUserDbId): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO user_policy_claims (user_id, client_id, updated_by_user_id, updated_at, service, provisos, resource)
         VALUES (?, NULL, ?, NOW(), ?, ?, ?)',
    );
    $stmt->execute([
        $userDbId,
        $updatedByUserDbId,
        ServiceCatalog::Idp->value,
        ':0::::',
        'IDP/EditClient',
    ]);
}

/**
 * Identity registry M1: purge claimed/tombstoned/admin-reserved rows and
 * audit entries between tests, then restore the reserved-name seed floor
 * (an admin release in one test must not leak into the next).
 */
function purgeUsernameRegistry(PDO $pdo): void
{
    $pdo->exec('DELETE FROM registry_audit_log');
    $pdo->exec("DELETE FROM username_claims WHERE source <> 'seed'");
    $stmt = $pdo->prepare(
        "INSERT IGNORE INTO username_claims
            (username, user_id, former_user_id, status, source, note, claimed_at, updated_at)
         VALUES (?, NULL, NULL, 'reserved', 'seed', 'Reserved by identity registry seed (M1)', NOW(), NOW())",
    );
    foreach (\Amtgard\IdP\Services\Username\UsernameRegistry::RESERVED_NAMES as $name) {
        $stmt->execute([$name]);
    }
    $pdo->exec("UPDATE users SET username = '' WHERE username <> ''");
}


/**
 * Identity registry M4: purge hosts between tests and reset the serial
 * singleton so serial-monotonic assertions start from a known value.
 */
function purgeHostRegistry(PDO $pdo): void
{
    // M6: reset primary-home preferences first (the FK would SET NULL
    // on host delete; the deprecated visibility column stays pinned
    // 'public' — primary home is always public when set).
    $pdo->exec(
        "UPDATE users SET primary_host_id = NULL, primary_home_visibility = 'public' "
        . "WHERE primary_host_id IS NOT NULL OR primary_home_visibility <> 'public'",
    );
    $pdo->exec('DELETE FROM hosts');
    $pdo->exec('UPDATE host_registry_meta SET serial = 0, updated_at = NULL WHERE id = 1');
}
