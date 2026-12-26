<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Primary home is ALWAYS PUBLIC when set (Noah 2026-12-26: kingdom
 * host affiliation is not sensitive — it is public in ORK — so the
 * private/public toggle is dropped).
 *
 * For environments where 20261226000000 already ran with the
 * visibility-gated projection (gamma): replace the rebuild
 * procedure and the hosts fan-out trigger with visibility-free
 * versions, flip every existing private row to 'public' (the
 * deprecated column is kept and pinned 'public' so a code rollback
 * stays consistent; nothing reads it), and backfill
 * user_search_index.primary_home for every user whose primary host
 * is set and active. Fresh installs get the same end state: the
 * create migration is already visibility-free and this migration
 * is then a no-op rewrite + backfill.
 *
 * Order matters: procedure/trigger are replaced BEFORE the users
 * update, so the users trigger rebuilds index rows under the new
 * always-public rule.
 *
 * down() restores the visibility-gated procedure/trigger and
 * recomputes the index under that rule; it does not flip
 * visibility values back (that would re-hide homes users set
 * under the always-public rule).
 */
final class PrimaryHomeAlwaysPublic extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('DROP PROCEDURE IF EXISTS rebuild_user_search_index');
        $this->execute(<<<'SQL'
            CREATE PROCEDURE rebuild_user_search_index(IN p_search_key VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci)
            BEGIN
                IF p_search_key IS NULL OR p_search_key = '' THEN
                    SELECT 1 INTO @noop;
                ELSEIF NOT EXISTS (SELECT 1 FROM users WHERE user_id = p_search_key) THEN
                    DELETE FROM user_search_index WHERE search_key = p_search_key;
                ELSE
                    INSERT INTO user_search_index
                        (search_key, username, name, email, primary_home, updated_at)
                    SELECT
                        u.user_id,
                        c.username,
                        NULLIF(TRIM(CONCAT_WS(' ',
                            NULLIF(TRIM(u.first_name), ''),
                            NULLIF(TRIM(u.last_name), ''))), ''),
                        NULLIF(TRIM(u.email), ''),
                        CASE WHEN h.status = 'active'
                             THEN h.domain ELSE NULL END,
                        NOW()
                    FROM users u
                    LEFT JOIN username_claims c
                        ON c.user_id = u.user_id AND c.status = 'claimed'
                    LEFT JOIN hosts h ON h.id = u.primary_host_id
                    WHERE u.user_id = p_search_key
                    ON DUPLICATE KEY UPDATE
                        username = VALUES(username),
                        name = VALUES(name),
                        email = VALUES(email),
                        primary_home = VALUES(primary_home),
                        updated_at = VALUES(updated_at);
                END IF;
            END
            SQL);

        $this->execute('DROP TRIGGER IF EXISTS trg_user_search_index_hosts_au');
        $this->execute(
            'CREATE TRIGGER trg_user_search_index_hosts_au AFTER UPDATE ON hosts '
            . 'FOR EACH ROW UPDATE user_search_index i '
            . 'JOIN users u ON u.user_id = i.search_key '
            . "SET i.primary_home = CASE WHEN NEW.status = 'active' "
            . 'THEN NEW.domain ELSE NULL END, '
            . 'i.updated_at = NOW() WHERE u.primary_host_id = NEW.id',
        );

        // Existing private rows become public (always-public rule).
        // The users AU trigger rebuilds each index row as this runs.
        $this->execute(
            "UPDATE users SET primary_home_visibility = 'public' "
            . "WHERE primary_home_visibility <> 'public'",
        );

        // Backfill every index row from the primary tables.
        $this->execute(<<<'SQL'
            INSERT INTO user_search_index
                (search_key, username, name, email, primary_home, updated_at)
            SELECT
                u.user_id,
                c.username,
                NULLIF(TRIM(CONCAT_WS(' ',
                    NULLIF(TRIM(u.first_name), ''),
                    NULLIF(TRIM(u.last_name), ''))), ''),
                NULLIF(TRIM(u.email), ''),
                CASE WHEN h.status = 'active'
                     THEN h.domain ELSE NULL END,
                NOW()
            FROM users u
            LEFT JOIN username_claims c
                ON c.user_id = u.user_id AND c.status = 'claimed'
            LEFT JOIN hosts h ON h.id = u.primary_host_id
            WHERE u.user_id IS NOT NULL AND u.user_id <> ''
            ON DUPLICATE KEY UPDATE
                username = VALUES(username),
                name = VALUES(name),
                email = VALUES(email),
                primary_home = VALUES(primary_home),
                updated_at = VALUES(updated_at)
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP PROCEDURE IF EXISTS rebuild_user_search_index');
        $this->execute(<<<'SQL'
            CREATE PROCEDURE rebuild_user_search_index(IN p_search_key VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci)
            BEGIN
                IF p_search_key IS NULL OR p_search_key = '' THEN
                    SELECT 1 INTO @noop;
                ELSEIF NOT EXISTS (SELECT 1 FROM users WHERE user_id = p_search_key) THEN
                    DELETE FROM user_search_index WHERE search_key = p_search_key;
                ELSE
                    INSERT INTO user_search_index
                        (search_key, username, name, email, primary_home, updated_at)
                    SELECT
                        u.user_id,
                        c.username,
                        NULLIF(TRIM(CONCAT_WS(' ',
                            NULLIF(TRIM(u.first_name), ''),
                            NULLIF(TRIM(u.last_name), ''))), ''),
                        NULLIF(TRIM(u.email), ''),
                        CASE WHEN u.primary_home_visibility = 'public'
                                  AND h.status = 'active'
                             THEN h.domain ELSE NULL END,
                        NOW()
                    FROM users u
                    LEFT JOIN username_claims c
                        ON c.user_id = u.user_id AND c.status = 'claimed'
                    LEFT JOIN hosts h ON h.id = u.primary_host_id
                    WHERE u.user_id = p_search_key
                    ON DUPLICATE KEY UPDATE
                        username = VALUES(username),
                        name = VALUES(name),
                        email = VALUES(email),
                        primary_home = VALUES(primary_home),
                        updated_at = VALUES(updated_at);
                END IF;
            END
            SQL);

        $this->execute('DROP TRIGGER IF EXISTS trg_user_search_index_hosts_au');
        $this->execute(
            'CREATE TRIGGER trg_user_search_index_hosts_au AFTER UPDATE ON hosts '
            . 'FOR EACH ROW UPDATE user_search_index i '
            . 'JOIN users u ON u.user_id = i.search_key '
            . "SET i.primary_home = CASE WHEN u.primary_home_visibility = 'public' "
            . "AND NEW.status = 'active' THEN NEW.domain ELSE NULL END, "
            . 'i.updated_at = NOW() WHERE u.primary_host_id = NEW.id',
        );

        $this->execute(
            'UPDATE user_search_index i '
            . 'JOIN users u ON u.user_id = i.search_key '
            . 'LEFT JOIN hosts h ON h.id = u.primary_host_id '
            . "SET i.primary_home = CASE WHEN u.primary_home_visibility = 'public' "
            . "AND h.status = 'active' THEN h.domain ELSE NULL END, "
            . 'i.updated_at = NOW()',
        );
    }
}
