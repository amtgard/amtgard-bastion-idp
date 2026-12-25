<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Identity registry M4 (design §4.1): hosts is the federation directory /
 * allowlist source of record; host_registry_meta is the singleton serial
 * counter incremented on every host mutation so the signed registry
 * document (M5) is monotonic and rollback/replay is detectable.
 *
 * Registry != authorization: join_policy is declared by the host and only
 * published here; nothing in these tables grants rights inside a host.
 * Host rows are seeded by bin/seed-hosts.php with operator-confirmed
 * values at deploy time — never hardcoded in a migration.
 *
 * down() drops both tables and is data-destructive; rollback is
 * revert-code-first, migrate-down only with a backup and explicit
 * say-so (design §9).
 */
final class CreateHostRegistry extends AbstractMigration
{
    public function up(): void
    {
        $this->table('hosts')
            ->addColumn('domain', 'string', ['limit' => 255])
            ->addColumn('display_name', 'string', ['limit' => 255])
            ->addColumn('community', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('environment', 'enum', ['values' => ['prod', 'staging']])
            ->addColumn('status', 'enum', [
                'values' => ['pending', 'active', 'suspended', 'removed'],
                'default' => 'pending',
            ])
            ->addColumn('status_reason', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('status_changed_at', 'datetime', ['null' => true])
            ->addColumn('join_policy', 'enum', [
                'values' => ['open', 'approval', 'invite_only'],
                'default' => 'approval',
            ])
            ->addColumn('flarum_url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('matrix_server_name', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('matrix_homeserver_url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('mas_issuer', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('element_url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('admin_contact', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('client_ids', 'text', ['null' => true])
            ->addColumn('signing_key_fingerprint', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addColumn('updated_at', 'datetime')
            ->addIndex(['domain'], ['unique' => true, 'name' => 'ux_hosts_domain'])
            ->addIndex(['environment', 'status'], ['name' => 'ix_hosts_environment_status'])
            ->create();

        $this->table('host_registry_meta', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer')
            ->addColumn('serial', 'biginteger', ['default' => 0])
            ->addColumn('updated_at', 'datetime', ['null' => true])
            ->create();

        $this->execute(
            'INSERT INTO host_registry_meta (id, serial, updated_at) VALUES (1, 0, NULL)',
        );
    }

    public function down(): void
    {
        $this->table('host_registry_meta')->drop()->save();
        $this->table('hosts')->drop()->save();
    }
}
