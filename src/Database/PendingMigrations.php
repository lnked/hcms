<?php

declare(strict_types=1);

namespace Cms\Database;

use Cms\Core\Paths;
use Cms\Core\Settings;
use Cms\Core\Version;
use Cms\Media\MediaRefService;
use RuntimeException;
use Throwable;

final class PendingMigrations
{
    public const CHECKED = 'db.boot_checked';

    // Bump when editing an existing SQL file or a repair. New file names invalidate automatically.
    private const CHECK_REVISION = 3;
    private const LOCK_TIMEOUT_SECONDS = 30;
    private const MIGRATIONS = 'db.migrations';
    private const MEDIA_COLUMNS = 'db.media_columns_json';
    private const MEDIA_REFS = 'db.media_refs_backfill';
    private const STATE_KEYS = [self::MIGRATIONS, self::MEDIA_COLUMNS, self::MEDIA_REFS, self::CHECKED];

    /** @param list<string> $keys */
    public static function boot(Connection $db, Paths $paths, Settings $settings, array $keys): void
    {
        $keys = array_merge($keys, self::STATE_KEYS);
        $settings->preload($keys);
        $files = self::files($paths);
        if (self::current($settings, $files, self::version($paths, $files))) {
            return;
        }

        self::check($db, $paths, $settings, $keys, false);
    }

    // Explicit diagnostics and both update paths must run repairs even for a current installation.
    public static function apply(Connection $db, Paths $paths, Settings $settings): void
    {
        self::check($db, $paths, $settings, self::STATE_KEYS, true);
    }

    /** @param list<string> $keys */
    private static function check(Connection $db, Paths $paths, Settings $settings, array $keys, bool $force): void
    {
        self::withLock($db, static function () use ($db, $paths, $settings, $keys, $force): void {
            // Another startup or a restore can change both the journal and security settings while we wait.
            $settings->preload($keys);
            if ($force && $settings->get(self::CHECKED) !== null) {
                $settings->set(self::CHECKED, null);
            }
            $files = self::files($paths);
            $version = self::version($paths, $files);
            if (!$force && self::current($settings, $files, $version)) {
                return;
            }

            if ($settings->get(self::CHECKED) !== null) {
                $settings->set(self::CHECKED, null);
            }
            self::migrate($db, $settings, $files);
            if ($settings->get(self::MEDIA_COLUMNS) !== null && $settings->get(self::MEDIA_REFS) !== null) {
                $settings->set(self::CHECKED, $version);
            }
        });
    }

    /** @return list<string> */
    private static function files(Paths $paths): array
    {
        $files = glob($paths->migrations() . '/*.sql', GLOB_ERR);
        if (!$files) {
            throw new RuntimeException('Migration files not found');
        }

        return $files;
    }

    /** @param list<string> $files */
    private static function version(Paths $paths, array $files): string
    {
        $installation = file_get_contents($paths->installedLock());
        if ($installation === false) {
            throw new RuntimeException('Cannot read installation lock');
        }

        return hash('sha256', serialize([
            $paths->root, $installation, Version::current(), self::CHECK_REVISION, array_map('basename', $files),
        ]));
    }

    /** @param list<string> $files */
    private static function current(Settings $settings, array $files, string $version): bool
    {
        $applied = $settings->get(self::MIGRATIONS);

        return $settings->get(self::CHECKED) === $version
            && \is_array($applied)
            && array_diff(array_map('basename', $files), $applied) === []
            && $settings->get(self::MEDIA_COLUMNS) !== null
            && $settings->get(self::MEDIA_REFS) !== null;
    }

    /** @param callable():void $operation */
    public static function withLock(Connection $db, callable $operation): void
    {
        $database = $db->selectOne('SELECT DATABASE() AS name');
        $name = hash('sha256', 'hcms:' . ($database['name'] ?? ''));
        $row = $db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, self::LOCK_TIMEOUT_SECONDS]);
        if ((int) ($row['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Cannot acquire the database migration lock');
        }

        try {
            $operation();
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    /** @param list<string> $files */
    private static function migrate(Connection $db, Settings $settings, array $files): void
    {
        $appliedRaw = $settings->get(self::MIGRATIONS);
        /** @var list<string> $applied */
        $applied = \is_array($appliedRaw) ? array_values(array_map('strval', $appliedRaw)) : [];
        $changed = false;
        foreach ($files as $file) {
            $name = basename($file);
            if (\in_array($name, $applied, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Cannot read migration: ' . $name);
            }
            foreach (explode(';', $sql) as $raw) {
                $statement = self::stripLeadingSqlComments(trim($raw));
                if ($statement === '' || self::hasRateLimitIndex($db, $statement)) {
                    continue;
                }
                try {
                    $db->execRaw($statement);
                } catch (Throwable $e) {
                    // Mid-file failure after ADD COLUMN leaves installs stuck on retry
                    // (Duplicate column). Skip only that recoverable case.
                    if (!self::isIgnorableMigrationError($statement, $e)) {
                        throw $e;
                    }
                }
            }
            $applied[] = $name;
            $changed = true;
        }
        if ($changed) {
            $settings->set(self::MIGRATIONS, $applied);
        }

        // Outside .sql on purpose: update runs PendingMigrations from a stale
        // in-request class after swap, so ADD COLUMN in 013.sql 1060's when the
        // column already exists from a previous failed attempt.
        // Also repairs installs where a leading `--` comment made the old
        // `str_starts_with($statement, '--')` skip the whole first ALTER and still mark the file applied.
        self::ensureAclEnabledColumn($db);
        self::ensureMediaUploadedByColumn($db);
        self::ensureWebhookPresetColumns($db);
        self::ensureFieldAclColumns($db);
        self::repairMediaColumns($db, $settings);
        self::backfillMediaRefs($db, $settings);
    }

    // 011 can be committed before its journal entry. Other ADD KEY statements must still fail on conflicts.
    private static function hasRateLimitIndex(Connection $db, string $statement): bool
    {
        $expected = 'ALTER TABLE cms_rate_limits ADD KEY idx_cms_rate_limits_window (window_start)';
        if (preg_replace('/\s+/', ' ', $statement) !== $expected) {
            return false;
        }

        $rows = $db->select("SHOW INDEX FROM cms_rate_limits WHERE Key_name = 'idx_cms_rate_limits_window'");
        if (\count($rows) !== 1) {
            return false;
        }
        $index = $rows[0];

        return $index['Column_name'] === 'window_start'
            && (int) $index['Non_unique'] === 1
            && $index['Sub_part'] === null
            && $index['Collation'] === 'A'
            && $index['Index_type'] === 'BTREE'
            && ($index['Visible'] ?? 'YES') === 'YES'
            && ($index['Ignored'] ?? 'NO') === 'NO';
    }

    /**
     * Drop full-line `--` comments so a header comment does not make the whole
     * statement look like a comment (and get skipped).
     */
    public static function stripLeadingSqlComments(string $statement): string
    {
        $lines = preg_split('/\R/', $statement) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }

    public static function ensureAclEnabledColumn(Connection $db): void
    {
        self::ensureColumn(
            $db,
            'cms_users',
            'acl_enabled',
            'ALTER TABLE cms_users ADD COLUMN acl_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER role',
        );
    }

    public static function ensureMediaUploadedByColumn(Connection $db): void
    {
        self::ensureColumn(
            $db,
            'cms_media',
            'uploaded_by',
            'ALTER TABLE cms_media ADD COLUMN uploaded_by BIGINT UNSIGNED NULL AFTER created_at',
        );
        $index = $db->selectOne(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_media'
               AND INDEX_NAME = 'idx_cms_media_uploaded_by' LIMIT 1",
        );
        if ($index === null) {
            $db->execRaw('ALTER TABLE cms_media ADD KEY idx_cms_media_uploaded_by (uploaded_by)');
        }
    }

    public static function ensureWebhookPresetColumns(Connection $db): void
    {
        self::ensureColumn(
            $db,
            'cms_webhooks',
            'preset',
            'ALTER TABLE cms_webhooks ADD COLUMN preset VARCHAR(32) NULL AFTER status',
        );
        self::ensureColumn(
            $db,
            'cms_webhooks',
            'payload_mode',
            "ALTER TABLE cms_webhooks ADD COLUMN payload_mode VARCHAR(32) NOT NULL DEFAULT 'hcms' AFTER preset",
        );
        self::ensureColumn(
            $db,
            'cms_webhooks',
            'headers_json',
            'ALTER TABLE cms_webhooks ADD COLUMN headers_json JSON NULL AFTER payload_mode',
        );
    }

    public static function ensureFieldAclColumns(Connection $db): void
    {
        self::ensureColumn(
            $db,
            'cms_user_resource_grants',
            'field_acl_json',
            'ALTER TABLE cms_user_resource_grants ADD COLUMN field_acl_json JSON NULL AFTER tabs_json',
        );
        self::ensureColumn(
            $db,
            'cms_user_resource_grants',
            'own_entries_only',
            'ALTER TABLE cms_user_resource_grants ADD COLUMN own_entries_only TINYINT(1) NOT NULL DEFAULT 0 AFTER field_acl_json',
        );
    }

    private static function ensureColumn(Connection $db, string $table, string $column, string $alterSql): void
    {
        $row = $db->selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND COLUMN_NAME = :column',
            ['table' => $table, 'column' => $column],
        );
        if ($row !== null && (int) $row['c'] > 0) {
            return;
        }

        try {
            $db->execRaw($alterSql);
        } catch (Throwable $e) {
            if (!self::isIgnorableMigrationError($alterSql, $e)) {
                throw $e;
            }
        }
    }

    private static function isIgnorableMigrationError(string $statement, Throwable $e): bool
    {
        $message = $e->getMessage();
        $duplicateColumn = str_contains($message, 'Duplicate column name')
            || str_contains($message, 'duplicate column')
            || str_contains($message, '42S21')
            || str_contains($message, '1060');
        if (!$duplicateColumn) {
            return false;
        }

        return preg_match('/^\s*ALTER\s+TABLE\b.*\bADD\s+COLUMN\b/is', $statement) === 1;
    }

    // Legacy markers were written even after a failed ALTER. Recheck the actual columns on every slow path.
    private static function repairMediaColumns(Connection $db, Settings $settings): void
    {
        $repair = new MediaColumnRepair($db);
        $repaired = $repair->run();
        $settings->set(self::MEDIA_COLUMNS, $repair->failed() ? null : $repaired);
    }

    private static function backfillMediaRefs(Connection $db, Settings $settings): void
    {
        $marker = self::MEDIA_REFS;
        if ($settings->get($marker) !== null) {
            return;
        }

        $table = $db->selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_media_refs'",
        );
        if ($table === null || (int) $table['c'] === 0) {
            return;
        }

        $count = (new MediaRefService($db))->backfillAll();
        $settings->set($marker, ['at' => date('c'), 'refs' => $count]);
    }
}
