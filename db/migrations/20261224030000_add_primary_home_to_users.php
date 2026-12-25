<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Identity registry M6 (design §5): primary-home preference. Routing /
 * discovery only — it moves and merges nothing and confers no
 * membership or rights in the chosen host (design invariant 4).
 *
 * primary_host_id is a nullable FK to hosts.id with ON DELETE SET NULL,
 * so removing a host row clears the preference instead of blocking the
 * delete; a suspended/removed host keeps the preference for
 * reinstatement and only the public claim is omitted.
 * primary_home_visibility defaults to private: the preference is
 * stored-only until the user explicitly makes it public.
 *
 * Additive columns: old code ignores them, so gb revert is a safe code
 * rollback; down() drops the columns and is data-destructive (design §9).
 */
final class AddPrimaryHomeToUsers extends AbstractMigration
{
    public function up(): void
    {
        $this->table('users')
            ->addColumn('primary_host_id', 'integer', [
                // hosts.id is unsigned (Phinx default PK); the FK
                // column must match signedness or MySQL rejects it.
                'signed' => false,
                'null' => true,
                'default' => null,
                'after' => 'username',
            ])
            ->addColumn('primary_home_visibility', 'enum', [
                'values' => ['private', 'public'],
                'default' => 'private',
                'null' => false,
                'after' => 'primary_host_id',
            ])
            ->addIndex(['primary_host_id'], ['name' => 'ix_users_primary_host_id'])
            ->update();

        $this->table('users')
            ->addForeignKey('primary_host_id', 'hosts', 'id', [
                'delete' => 'SET_NULL',
                'update' => 'NO_ACTION',
                'constraint' => 'fk_users_primary_host_id',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('users')
            ->dropForeignKey('primary_host_id')
            ->removeIndex(['primary_host_id'])
            ->removeColumn('primary_home_visibility')
            ->removeColumn('primary_host_id')
            ->update();
    }
}
