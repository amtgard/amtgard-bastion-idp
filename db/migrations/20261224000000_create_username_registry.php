<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Identity registry M1 (design §3): username_claims is the registry of
 * record, registry_audit_log is the shared operator-visible audit trail,
 * and users.username becomes the denormalized mirror of the claimed name.
 *
 * Reserved names are seeded here (the floor list from design §3.2, frozen
 * copy of UsernameRegistry::RESERVED_NAMES at M1). Legacy users.username
 * values that are valid + unique + non-reserved backfill as claimed/legacy;
 * anything else is cleared from the mirror with an audit entry and reported
 * in the migration output for admin arbitration — never silently suffixed.
 *
 * down() drops both tables and is data-destructive (claims lost); rollback
 * is revert-code-first, migrate-down only with a backup and explicit
 * say-so (design §9). Cleared legacy mirrors are not restored.
 */
final class CreateUsernameRegistry extends AbstractMigration
{
    /** @var list<string> */
    private const RESERVED_NAMES = [
        'admin', 'administrator', 'moderator', 'mod', 'system', 'root',
        'support', 'help', 'amtgard', 'idp', 'ork', 'rhorho', 'swordknight',
        'matrix', 'synapse', 'element', 'flarum', 'federation', 'registry',
        'official', 'staff', 'owner', 'security', 'abuse', 'postmaster',
        'webmaster', 'noreply', 'no-reply', 'everyone', 'here', 'channel',
        'room',
    ];

    private const PATTERN = '/^[a-z0-9][a-z0-9_-]{1,28}[a-z0-9]$/';

    public function up(): void
    {
        $this->table('username_claims', ['id' => false, 'primary_key' => ['username']])
            ->addColumn('username', 'string', ['limit' => 30])
            ->addColumn('user_id', 'string', ['limit' => 36, 'null' => true])
            ->addColumn('former_user_id', 'string', ['limit' => 36, 'null' => true])
            ->addColumn('status', 'enum', ['values' => ['claimed', 'reserved', 'tombstoned']])
            ->addColumn('source', 'string', ['limit' => 32])
            ->addColumn('note', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('claimed_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['user_id'], ['unique' => true, 'name' => 'ux_username_claims_user_id'])
            ->addIndex(['former_user_id'], ['name' => 'ix_username_claims_former_user_id'])
            ->addIndex(['status'], ['name' => 'ix_username_claims_status'])
            ->create();

        $this->table('registry_audit_log', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'string', ['limit' => 36])
            ->addColumn('actor_user_id', 'string', ['limit' => 36, 'null' => true])
            ->addColumn('action', 'string', ['limit' => 64])
            ->addColumn('subject', 'string', ['limit' => 255])
            ->addColumn('details', 'text', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['subject'], ['name' => 'ix_registry_audit_log_subject'])
            ->addIndex(['created_at'], ['name' => 'ix_registry_audit_log_created_at'])
            ->create();

        $pdo = $this->getAdapter()->getConnection();
        $now = date('Y-m-d H:i:s');

        $seed = $pdo->prepare(
            'INSERT INTO username_claims (username, user_id, former_user_id, status, source, note, claimed_at, updated_at)
             VALUES (?, NULL, NULL, \'reserved\', \'seed\', ?, ?, ?)',
        );
        foreach (self::RESERVED_NAMES as $name) {
            $seed->execute([$name, 'Reserved by identity registry seed (M1)', $now, $now]);
        }

        $this->backfillLegacyUsernames($pdo, $now);
    }

    public function down(): void
    {
        $this->table('registry_audit_log')->drop()->save();
        $this->table('username_claims')->drop()->save();
    }

    private function backfillLegacyUsernames(PDO $pdo, string $now): void
    {
        $rows = $pdo
            ->query("SELECT user_id, username FROM users WHERE username IS NOT NULL AND username <> ''")
            ->fetchAll(PDO::FETCH_ASSOC);

        $byNormalized = [];
        foreach ($rows as $row) {
            $byNormalized[strtolower(trim((string) $row['username']))][] = $row;
        }

        $insertClaim = $pdo->prepare(
            'INSERT INTO username_claims (username, user_id, former_user_id, status, source, note, claimed_at, updated_at)
             VALUES (?, ?, NULL, \'claimed\', \'legacy\', NULL, ?, ?)',
        );
        $setMirror = $pdo->prepare('UPDATE users SET username = ? WHERE user_id = ?');
        $insertAudit = $pdo->prepare(
            'INSERT INTO registry_audit_log (id, actor_user_id, action, subject, details, created_at)
             VALUES (?, NULL, ?, ?, ?, ?)',
        );

        foreach ($rows as $row) {
            $userId = (string) $row['user_id'];
            $original = trim((string) $row['username']);
            $normalized = strtolower($original);

            $reason = null;
            if (preg_match(self::PATTERN, $normalized) !== 1) {
                $reason = 'invalid';
            } elseif (in_array($normalized, self::RESERVED_NAMES, true)) {
                $reason = 'reserved';
            } elseif (count($byNormalized[$normalized]) > 1) {
                $reason = 'duplicate';
            }

            if ($reason === null) {
                $insertClaim->execute([$normalized, $userId, $now, $now]);
                $setMirror->execute([$normalized, $userId]);
                $insertAudit->execute([
                    self::uuid4(),
                    'username_claimed',
                    $normalized,
                    json_encode(['source' => 'legacy', 'user_uuid' => $userId]),
                    $now,
                ]);
                $this->report("legacy username backfilled: {$normalized} (user {$userId})");
            } else {
                $setMirror->execute(['', $userId]);
                $insertAudit->execute([
                    self::uuid4(),
                    'username_legacy_cleared',
                    $normalized,
                    json_encode(['reason' => $reason, 'original' => $original, 'user_uuid' => $userId]),
                    $now,
                ]);
                $this->report(
                    "legacy username NOT backfilled ({$reason}), mirror cleared for admin arbitration: "
                    . "{$original} (user {$userId})",
                );
            }
        }
    }

    private function report(string $line): void
    {
        if (method_exists($this, 'getOutput')) {
            $output = $this->getOutput();
            if ($output !== null) {
                $output->writeln($line);
                return;
            }
        }
        echo $line . PHP_EOL;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
