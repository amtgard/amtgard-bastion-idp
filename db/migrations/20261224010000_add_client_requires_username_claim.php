<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Identity registry M2 (design §3.3): per-client opt-in gate requiring a
 * claimed canonical username before authorize can consent/finalize, so the
 * claim mechanically precedes provisioning on that client. Default false:
 * every existing client is unaffected until an admin flips the flag.
 */
final class AddClientRequiresUsernameClaim extends AbstractMigration
{
    public function change(): void
    {
        $this->table('clients')
            ->addColumn('requires_username_claim', 'boolean', [
                'null' => false,
                'default' => false,
                'after' => 'is_dev',
            ])
            ->update();
    }
}
