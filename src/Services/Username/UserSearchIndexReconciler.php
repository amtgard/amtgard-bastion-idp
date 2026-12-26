<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

/**
 * Consistency check/repair for the denormalized user_search_index
 * (key/username/name/email/primary_home). primary_home is the
 * primary-host domain whenever set + host active (always public;
 * the deprecated visibility column is never consulted). Triggers
 * keep it current
 * in normal operation; this reconciler is the belt-and-braces job:
 * --check reports drift (missing/extra/stale rows), --fix rebuilds
 * the projection from the primary tables. See
 * bin/reconcile-user-search-index.php and
 * docs/username-search-api.md.
 */
final class UserSearchIndexReconciler
{
    /** Expected projection, computed from the primary tables. */
    public const EXPECTED_SQL = <<<'SQL'
        SELECT
            u.user_id AS search_key,
            c.username AS username,
            NULLIF(TRIM(CONCAT_WS(' ',
                NULLIF(TRIM(u.first_name), ''),
                NULLIF(TRIM(u.last_name), ''))), '') AS name,
            NULLIF(TRIM(u.email), '') AS email,
            CASE WHEN h.status = 'active'
                 THEN h.domain ELSE NULL END AS primary_home
        FROM users u
        LEFT JOIN username_claims c
            ON c.user_id = u.user_id AND c.status = 'claimed'
        LEFT JOIN hosts h ON h.id = u.primary_host_id
        WHERE u.user_id IS NOT NULL AND u.user_id <> ''
        SQL;

    public const INDEX_SQL =
        'SELECT search_key, username, name, email, primary_home FROM user_search_index';

    /** Full rebuild (backfill/repair); index is regenerable. */
    public const REBUILD_SQL = [
        'DELETE FROM user_search_index',
        'INSERT INTO user_search_index '
            . '(search_key, username, name, email, primary_home, updated_at) '
            . 'SELECT search_key, username, name, email, primary_home, NOW() FROM ('
            . self::EXPECTED_SQL . ') expected',
    ];

    /**
     * @param list<array<string, string|null>> $expected
     * @param list<array<string, string|null>> $actual
     * @return array{missing: list<string>, extra: list<string>, stale: list<string>}
     */
    public static function analyze(array $expected, array $actual): array
    {
        $expectedByKey = self::byKey($expected);
        $actualByKey = self::byKey($actual);
        $missing = [];
        $stale = [];
        foreach ($expectedByKey as $key => $row) {
            if (!isset($actualByKey[$key])) {
                $missing[] = $key;
            } elseif (self::normalizeRow($row) !== self::normalizeRow($actualByKey[$key])) {
                $stale[] = $key;
            }
        }
        $extra = array_values(array_diff(array_keys($actualByKey), array_keys($expectedByKey)));
        sort($missing);
        sort($extra);
        sort($stale);

        return ['missing' => $missing, 'extra' => $extra, 'stale' => $stale];
    }

    /** @param array{missing: list<string>, extra: list<string>, stale: list<string>} $drift */
    public static function isClean(array $drift): bool
    {
        return $drift['missing'] === [] && $drift['extra'] === [] && $drift['stale'] === [];
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @return array<string, array<string, string|null>>
     */
    private static function byKey(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['search_key']] = $row;
        }

        return $out;
    }

    /**
     * @param array<string, string|null> $row
     * @return array<string, string|null>
     */
    private static function normalizeRow(array $row): array
    {
        $out = [];
        foreach (['search_key', 'username', 'name', 'email', 'primary_home'] as $field) {
            $value = $row[$field] ?? null;
            $out[$field] = ($value === null || $value === '') ? null : (string) $value;
        }

        return $out;
    }
}
