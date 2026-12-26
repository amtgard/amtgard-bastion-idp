<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Denormalized searchable index (Noah 2026-12-26): just names.
 *
 * user_search_index(search_key, username, name, email, primary_home)
 * is a read-optimized projection of users + username_claims + hosts
 * for partial (prefix) people search by relying parties. Searchable
 * keys (username, name, email) are indexed; the utf8mb4 ci
 * collation makes prefix LIKE case-insensitive over the indexes.
 * Email is a search key only and is never returned by the API.
 * primary_home is the public primary-host domain or NULL (private,
 * unset, or inactive host), matching the amtgard_primary_home claim
 * rule. username is the claimed canonical name or NULL; the API
 * only returns rows with a username.
 *
 * Consistency: a rebuild procedure recomputes one row from the
 * primary tables; triggers on users / username_claims / hosts call
 * it (hosts update/delete fan out directly, since FK SET NULL does
 * not fire users triggers). The migration backfills every user.
 * bin/reconcile-user-search-index.php checks/repairs drift.
 *
 * down() drops triggers, procedure, and table; the index is fully
 * regenerable from the primary tables.
 */
final class CreateUserSearchIndex extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE user_search_index (
                search_key VARCHAR(36) NOT NULL,
                username VARCHAR(30) NULL,
                name VARCHAR(255) NULL,
                email VARCHAR(255) NULL,
                primary_home VARCHAR(255) NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (search_key),
                UNIQUE KEY ux_user_search_index_username (username),
                KEY ix_user_search_index_name (name),
                KEY ix_user_search_index_email (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // One-row rebuild from the primary tables. Username comes
        // from the registry of record (claimed only), never the
        // users.username mirror.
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

        foreach ([
            'CREATE TRIGGER trg_user_search_index_users_ai AFTER INSERT ON users '
                . 'FOR EACH ROW CALL rebuild_user_search_index(NEW.user_id)',
            'CREATE TRIGGER trg_user_search_index_users_au AFTER UPDATE ON users '
                . 'FOR EACH ROW BEGIN '
                . 'IF OLD.user_id <> NEW.user_id THEN '
                . 'DELETE FROM user_search_index WHERE search_key = OLD.user_id; END IF; '
                . 'CALL rebuild_user_search_index(NEW.user_id); END',
            'CREATE TRIGGER trg_user_search_index_users_ad AFTER DELETE ON users '
                . 'FOR EACH ROW DELETE FROM user_search_index WHERE search_key = OLD.user_id',
            'CREATE TRIGGER trg_user_search_index_claims_ai AFTER INSERT ON username_claims '
                . 'FOR EACH ROW CALL rebuild_user_search_index(NEW.user_id)',
            'CREATE TRIGGER trg_user_search_index_claims_au AFTER UPDATE ON username_claims '
                . 'FOR EACH ROW BEGIN '
                . 'CALL rebuild_user_search_index(OLD.user_id); '
                . 'CALL rebuild_user_search_index(NEW.user_id); END',
            'CREATE TRIGGER trg_user_search_index_claims_ad AFTER DELETE ON username_claims '
                . 'FOR EACH ROW CALL rebuild_user_search_index(OLD.user_id)',
            // Host domain/status changes fan out to every user who
            // picked that host; FK SET NULL on host delete does not
            // fire users triggers, so clear primary_home BEFORE DELETE.
            'CREATE TRIGGER trg_user_search_index_hosts_au AFTER UPDATE ON hosts '
                . 'FOR EACH ROW UPDATE user_search_index i '
                . 'JOIN users u ON u.user_id = i.search_key '
                . "SET i.primary_home = CASE WHEN u.primary_home_visibility = 'public' "
                . "AND NEW.status = 'active' THEN NEW.domain ELSE NULL END, "
                . 'i.updated_at = NOW() WHERE u.primary_host_id = NEW.id',
            'CREATE TRIGGER trg_user_search_index_hosts_bd BEFORE DELETE ON hosts '
                . 'FOR EACH ROW UPDATE user_search_index i '
                . 'JOIN users u ON u.user_id = i.search_key '
                . 'SET i.primary_home = NULL, i.updated_at = NOW() '
                . 'WHERE u.primary_host_id = OLD.id',
        ] as $trigger) {
            $this->execute($trigger);
        }

        // Backfill every existing user.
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
                CASE WHEN u.primary_home_visibility = 'public'
                          AND h.status = 'active'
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
        foreach ([
            'DROP TRIGGER IF EXISTS trg_user_search_index_hosts_bd',
            'DROP TRIGGER IF EXISTS trg_user_search_index_hosts_au',
            'DROP TRIGGER IF EXISTS trg_user_search_index_claims_ad',
            'DROP TRIGGER IF EXISTS trg_user_search_index_claims_au',
            'DROP TRIGGER IF EXISTS trg_user_search_index_claims_ai',
            'DROP TRIGGER IF EXISTS trg_user_search_index_users_ad',
            'DROP TRIGGER IF EXISTS trg_user_search_index_users_au',
            'DROP TRIGGER IF EXISTS trg_user_search_index_users_ai',
            'DROP PROCEDURE IF EXISTS rebuild_user_search_index',
            'DROP TABLE IF EXISTS user_search_index',
        ] as $statement) {
            $this->execute($statement);
        }
    }
}
