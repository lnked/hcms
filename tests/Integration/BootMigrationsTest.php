<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Backup\SqlDumper;
use Cms\Backup\SqlRestorer;
use Cms\Core\Paths;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\Database\MigrationService;
use Cms\Database\PendingMigrations;
use Cms\Database\SchemaDiff;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldService;
use Cms\Fields\FieldTypeRegistry;
use Cms\Fields\SqlTypeMapper;
use Cms\Http\Kernel;
use Cms\Install\Installer;
use Cms\Resources\ResourceRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class BootMigrationsTest extends TestCase
{
    private const MARKER = 'db.boot_checked';
    private const TTL = 'auth.admin_token_ttl_hours';
    private const TTL_HOURS = 42;
    private const DEFAULT_TTL = 12;
    private const WAIT_SECONDS = 5;
    private const POLL_MICROSECONDS = 10000;
    private const MAX_BOOT_SELECTS = 2;

    private Connection $db;
    private Settings $settings;
    private Paths $paths;
    private string $database;
    /** @var array<string, mixed> */
    private array $environment;

    protected function setUp(): void
    {
        $dsn = getenv('CMS_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set CMS_TEST_DSN to run MySQL integration tests');
        }

        $this->environment = $_ENV;
        $user = getenv('CMS_TEST_DB_USER') ?: 'root';
        $password = getenv('CMS_TEST_DB_PASS') ?: '';
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->database = 'hcms_boot_' . bin2hex(random_bytes(6));
        $pdo->exec('CREATE DATABASE ' . $this->database);
        $pdo->exec('USE ' . $this->database);
        $this->db = new Connection($pdo);
        $this->settings = new Settings($this->db);
        $this->paths = new Paths(sys_get_temp_dir() . '/' . $this->database);
        mkdir($this->paths->storage(), 0700, true);
        mkdir($this->paths->migrations(), 0700, true);
        file_put_contents($this->paths->installedLock(), 'initial');
        $files = glob(\dirname(__DIR__, 2) . '/database/migrations/*.sql');
        foreach ($files as $file) {
            copy($file, $this->paths->migrations() . '/' . basename($file));
        }
        (new Installer($this->paths))->runMigrations($this->db);
        $this->settings->set('db.migrations', array_map('basename', $files));
        preg_match('/(?:^|;)host=([^;]+)/', substr($dsn, \strlen('mysql:')), $host);
        preg_match('/;port=(\d+)/', $dsn, $port);
        $_ENV['DB_HOST'] = $host[1] ?? '127.0.0.1';
        $_ENV['DB_PORT'] = $port[1] ?? '3306';
        $_ENV['DB_DATABASE'] = $this->database;
        $_ENV['DB_USERNAME'] = $user;
        $_ENV['DB_PASSWORD'] = $password;
    }

    protected function tearDown(): void
    {
        if (isset($this->environment)) {
            $_ENV = $this->environment;
        }
        if (isset($this->db)) {
            $this->db->execRaw('DROP DATABASE ' . $this->database);
        }
        if (isset($this->paths)) {
            foreach (glob($this->paths->migrations() . '/*') as $file) {
                unlink($file);
            }
            unlink($this->paths->installedLock());
            if (is_dir($this->paths->cache())) {
                rmdir($this->paths->cache());
            }
            rmdir($this->paths->storage());
            rmdir($this->paths->migrations());
            rmdir(\dirname($this->paths->migrations()));
            rmdir($this->paths->root);
        }
    }

    public function testProjectionPreservesTypesMissesAndReadAfterWrite(): void
    {
        $this->settings->set(self::TTL, (string) self::TTL_HOURS);
        $this->settings->preload([self::TTL, 'missing']);
        $before = $this->selects($this->db);
        self::assertSame(self::DEFAULT_TTL, $this->settings->int(self::TTL, self::DEFAULT_TTL));
        self::assertSame((string) self::TTL_HOURS, $this->settings->string(self::TTL, ''));
        self::assertNull($this->settings->get('missing'));
        self::assertSame($before, $this->selects($this->db));
        $this->settings->set(self::TTL, self::TTL_HOURS);
        $this->settings->set('missing', (object) ['flag' => false]);
        self::assertSame(self::TTL_HOURS, $this->settings->int(self::TTL, self::DEFAULT_TTL));
        self::assertSame('', $this->settings->string(self::TTL, ''));
        self::assertSame(['flag' => false], $this->settings->get('missing'));
    }

    public function testColdBootRepairsAndWarmKernelStaysWithinBudget(): void
    {
        $this->db->execRaw('ALTER TABLE cms_webhooks DROP COLUMN headers_json');
        $this->settings->set(self::TTL, self::TTL_HOURS);
        Kernel::boot($this->paths->root);
        $this->db->select('SELECT headers_json FROM cms_webhooks LIMIT 0');
        $kernel = Kernel::boot($this->paths->root);
        self::assertSame(self::TTL_HOURS, (new ReflectionProperty(Kernel::class, 'adminTtlHours'))->getValue($kernel));
        $pdo = new class ((string) getenv('CMS_TEST_DSN'), $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']) extends PDO {
            /** @var list<string> */
            public array $queries = [];

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->queries[] = $query;

                return parent::prepare($query, $options);
            }
        };
        $pdo->exec('USE ' . $this->database);
        $settings = (new ReflectionMethod(Kernel::class, 'bootSettings'))->invoke(null, new Connection($pdo), $this->paths);
        $keys = [
            self::TTL, 'security.login_window_seconds', 'security.login_max_attempts',
            'security.rate_limit_ip_per_minute', 'security.rate_limit_token_per_minute',
            'security.rate_limit_api_token_per_minute', 'security.rate_limit_media_per_minute',
            'security.rate_limit_anon_write_per_minute',
        ];
        foreach ($keys as $key) {
            $settings->int($key, self::DEFAULT_TTL);
        }
        self::assertLessThanOrEqual(self::MAX_BOOT_SELECTS, \count($pdo->queries));
        self::assertStringContainsString('FROM cms_settings WHERE `key` IN', $pdo->queries[0]);
        self::assertStringNotContainsStringIgnoringCase('information_schema', implode(' ', $pdo->queries));
        self::assertNotNull($this->settings->get(self::MARKER));
    }

    public function testExplicitCheckAndInstallationChangeBypassWarmMarker(): void
    {
        Kernel::boot($this->paths->root);
        $first = $this->settings->get(self::MARKER);
        $this->db->execRaw('ALTER TABLE cms_users DROP COLUMN acl_enabled');
        PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
        $this->db->select('SELECT acl_enabled FROM cms_users LIMIT 0');
        $this->db->execRaw('ALTER TABLE cms_users DROP COLUMN acl_enabled');
        file_put_contents($this->paths->installedLock(), 'second');
        Kernel::boot($this->paths->root);
        $this->db->select('SELECT acl_enabled FROM cms_users LIMIT 0');
        self::assertNotSame($first, $this->settings->get(self::MARKER));
    }

    public function testLegacyMediaMarkerDoesNotHideAFailedRepair(): void
    {
        $this->applyPostsSchema([['name' => 'cover', 'type' => 'image', 'nullable' => false]]);
        $this->db->execRaw('ALTER TABLE res_posts MODIFY cover BIGINT UNSIGNED NOT NULL, ADD KEY idx_cover (cover)');
        $this->db->execRaw('INSERT INTO res_posts (cover, created_at, updated_at) VALUES (42, NOW(), NOW())');
        $this->settings->set('db.media_columns_json', []);
        Kernel::boot($this->paths->root);
        self::assertNull($this->settings->get(self::MARKER));
        self::assertNull($this->settings->get('db.media_columns_json'));

        $this->db->execRaw('ALTER TABLE res_posts DROP KEY idx_cover');
        Kernel::boot($this->paths->root);
        self::assertSame(['res_posts.cover'], $this->settings->get('db.media_columns_json'));
        self::assertNotNull($this->settings->get(self::MARKER));
        self::assertSame('42', (string) $this->db->selectOne('SELECT cover FROM res_posts')['cover']);
        $column = $this->db->selectOne("SHOW COLUMNS FROM res_posts LIKE 'cover'");
        self::assertSame('json', $column['Type']);
        self::assertSame('NO', $column['Null']);

        $this->db->execRaw('ALTER TABLE res_posts MODIFY cover BIGINT UNSIGNED NULL');
        PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
        $column = $this->db->selectOne("SHOW COLUMNS FROM res_posts LIKE 'cover'");
        self::assertSame('json', $column['Type']);
        self::assertSame('YES', $column['Null']);
    }

    public function testPendingMediaTypesDoNotRewriteAppliedStringOrRelation(): void
    {
        [$service, $id] = $this->applyPostsSchema([
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'author', 'type' => 'relation', 'config' => ['relatedSlug' => 'posts', 'cardinality' => 'manyToOne']],
        ]);
        // An index could independently prevent the invalid ALTER and hide a bad candidate selection.
        $key = $this->db->selectOne("SHOW INDEX FROM res_posts WHERE Column_name = 'author'");
        $this->db->execRaw('ALTER TABLE res_posts DROP KEY `' . $key['Key_name'] . '`');
        $this->db->execRaw("INSERT INTO res_posts (title, author, created_at, updated_at) VALUES ('42', 42, NOW(), NOW())");
        $before = $this->db->select('SHOW COLUMNS FROM res_posts');
        $service->replaceSchema($id, [
            ['name' => 'title', 'type' => 'image'],
            ['name' => 'author', 'type' => 'file'],
        ]);
        $this->settings->set('db.media_columns_json', []);
        Kernel::boot($this->paths->root);
        self::assertSame($before, $this->db->select('SHOW COLUMNS FROM res_posts'));
        self::assertSame([], $this->settings->get('db.media_columns_json'));
    }

    public function testMissingCurrentRevisionDoesNotAuthorizeLegacyRepair(): void
    {
        $this->applyPostsSchema([['name' => 'cover', 'type' => 'image']]);
        $this->db->execRaw('ALTER TABLE res_posts MODIFY cover BIGINT UNSIGNED');
        $this->db->execRaw('UPDATE cms_resources SET schema_version = schema_version + 1');
        $before = $this->db->select('SHOW COLUMNS FROM res_posts');
        Kernel::boot($this->paths->root);
        self::assertSame($before, $this->db->select('SHOW COLUMNS FROM res_posts'));
    }

    public function testMariaDbJsonRepresentationIsNotRewritten(): void
    {
        $this->applyPostsSchema([['name' => 'cover', 'type' => 'file', 'nullable' => false]]);
        $this->db->execRaw('ALTER TABLE res_posts MODIFY cover LONGTEXT NOT NULL CHECK (JSON_VALID(cover))');
        $before = $this->db->select('SHOW CREATE TABLE res_posts');
        Kernel::boot($this->paths->root);
        PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
        self::assertSame($before, $this->db->select('SHOW CREATE TABLE res_posts'));
        self::assertSame([], $this->settings->get('db.media_columns_json'));
        self::assertNotNull($this->settings->get(self::MARKER));
    }

    /**
     * @param list<array<string, mixed>> $schema
     * @return array{FieldService, int}
     */
    private function applyPostsSchema(array $schema): array
    {
        $this->db->execRaw(
            "INSERT INTO cms_content_types (name, slug, label, created_at, updated_at)
             VALUES ('posts', 'posts', 'Posts', NOW(), NOW())",
        );
        $this->db->execRaw(
            "INSERT INTO cms_resources (content_type_id, slug, endpoint, settings_json, created_at, updated_at)
             VALUES (LAST_INSERT_ID(), 'posts', '/api/posts', '{}', NOW(), NOW())",
        );
        $id = (int) $this->db->lastInsertId();
        $resources = new ResourceRepository($this->db);
        $fields = new FieldRepository($this->db);
        $types = new FieldTypeRegistry();
        $service = new FieldService($this->db, $fields, $resources, $types);
        $service->replaceSchema($id, $schema);
        $migration = new MigrationService($this->db, $resources, $fields, new SqlTypeMapper($types), new SchemaDiff());
        $migration->applyForResource($id);

        return [$service, $id];
    }

    public function testInterruptedIndexMigrationAcceptsOnlyTheExpectedDefinition(): void
    {
        $migration = '011_cms_rate_limits_window_index.sql';
        $journal = array_values(array_diff($this->settings->get('db.migrations'), [$migration]));
        $this->settings->set('db.migrations', $journal);
        Kernel::boot($this->paths->root);
        self::assertContains($migration, $this->settings->get('db.migrations'));
        $this->settings->set('db.migrations', $journal);
        $this->db->execRaw(
            'ALTER TABLE cms_rate_limits DROP KEY idx_cms_rate_limits_window,
             ADD KEY idx_cms_rate_limits_window (window_start, hits)',
        );
        try {
            Kernel::boot($this->paths->root);
            self::fail('An incompatible index must not complete migration 011');
        } catch (PDOException $e) {
            self::assertStringContainsString('Duplicate key name', $e->getMessage());
            self::assertNotContains($migration, $this->settings->get('db.migrations'));
            self::assertNull($this->settings->get(self::MARKER));
        }
    }

    public function testForcedCheckInvalidatesBeforeReadingMigrationDirectory(): void
    {
        Kernel::boot($this->paths->root);
        $this->db->execRaw('ALTER TABLE cms_users DROP COLUMN acl_enabled');
        $dir = $this->paths->migrations();
        rename($dir, $dir . '-old');
        try {
            PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
            self::fail('Expected missing migrations to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Migration files not found', $e->getMessage());
            self::assertNull($this->settings->get(self::MARKER));
        } finally {
            rename($dir . '-old', $dir);
        }

        Kernel::boot($this->paths->root);
        $this->db->select('SELECT acl_enabled FROM cms_users LIMIT 0');
        self::assertNotNull($this->settings->get(self::MARKER));
    }

    public function testInterruptedDdlIsRetriedAfterRepair(): void
    {
        Kernel::boot($this->paths->root);
        $file = $this->paths->migrations() . '/999_test.sql';
        $add = 'ALTER TABLE cms_users ADD COLUMN test_column INT;';
        file_put_contents($file, $add . 'ALTER TABLE absent_table ADD COLUMN other INT;');
        try {
            Kernel::boot($this->paths->root);
            self::fail('Expected a DDL failure');
        } catch (PDOException) {
            self::assertNull($this->settings->get(self::MARKER));
            self::assertNotContains(basename($file), $this->settings->get('db.migrations'));
        }
        file_put_contents($file, $add . 'ALTER TABLE cms_users ADD COLUMN other INT;');
        Kernel::boot($this->paths->root);
        $this->db->select('SELECT test_column, other FROM cms_users LIMIT 0');
        self::assertContains(basename($file), $this->settings->get('db.migrations'));
        self::assertNotNull($this->settings->get(self::MARKER));
    }

    public function testMissingMigrationsOrUnreadableSqlCannotRecordSuccess(): void
    {
        $dir = $this->paths->migrations();
        rename($dir, $dir . '-old');
        try {
            Kernel::boot($this->paths->root);
            self::fail('Expected missing migrations to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Migration files not found', $e->getMessage());
            self::assertNull($this->settings->get(self::MARKER));
        } finally {
            rename($dir . '-old', $dir);
        }

        file_put_contents($dir . '/999_empty.sql', '');
        try {
            Kernel::boot($this->paths->root);
            self::fail('Expected empty SQL to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('999_empty.sql', $e->getMessage());
            self::assertNull($this->settings->get(self::MARKER));
            self::assertNotContains('999_empty.sql', $this->settings->get('db.migrations'));
        }
    }

    public function testFailedForcedCheckClearsSuccessAndCanRecover(): void
    {
        Kernel::boot($this->paths->root);
        $this->db->execRaw('RENAME TABLE cms_webhooks TO old_webhooks');
        try {
            PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
            self::fail('Expected missing table to fail');
        } catch (PDOException) {
            self::assertNull($this->settings->get(self::MARKER));
        }
        $this->db->execRaw('RENAME TABLE old_webhooks TO cms_webhooks');
        $this->db->execRaw('ALTER TABLE cms_webhooks DROP COLUMN headers_json');
        Kernel::boot($this->paths->root);
        $this->db->select('SELECT headers_json FROM cms_webhooks LIMIT 0');
        self::assertNotNull($this->settings->get(self::MARKER));
    }

    public function testRestoreInvalidatesImportedSuccessEvenOnFailure(): void
    {
        Kernel::boot($this->paths->root);
        $path = $this->paths->root . '/dump.sql';
        try {
            (new SqlDumper($this->db))->dumpToFile($path);
            self::assertStringNotContainsString(self::MARKER, file_get_contents($path));
            $marker = $this->db->pdo()->quote(json_encode($this->settings->get(self::MARKER), JSON_THROW_ON_ERROR));
            $sql = "ALTER TABLE cms_users DROP COLUMN acl_enabled;
                    REPLACE INTO cms_settings (`key`, value_json, updated_at) VALUES ('db.boot_checked', $marker, NOW());";
            file_put_contents($path, $sql);
            (new SqlRestorer($this->db))->restoreFromFile($path);
            self::assertNull($this->settings->get(self::MARKER));
            Kernel::boot($this->paths->root);
            $this->db->select('SELECT acl_enabled FROM cms_users LIMIT 0');

            file_put_contents($path, $sql . 'ALTER TABLE absent_table ADD COLUMN other INT;');
            try {
                (new SqlRestorer($this->db))->restoreFromFile($path);
                self::fail('Expected failed restore');
            } catch (PDOException) {
                self::assertNull($this->settings->get(self::MARKER));
            }
            Kernel::boot($this->paths->root);
            $this->db->select('SELECT acl_enabled FROM cms_users LIMIT 0');
            self::assertNotNull($this->settings->get(self::MARKER));
        } finally {
            unlink($path);
        }
    }

    public function testWaitingBootRereadsMigrationJournalAndLimits(): void
    {
        $file = $this->paths->migrations() . '/999_once.sql';
        file_put_contents($file, 'CREATE TABLE boot_once (id INT PRIMARY KEY);');
        $lock = hash('sha256', 'hcms:' . $this->database);
        $this->db->selectOne('SELECT GET_LOCK(?, 0)', [$lock]);
        $code = <<<'CHILD'
            require 'vendor/autoload.php';
            $_ENV = json_decode(stream_get_contents(STDIN), true);
            $kernel = Cms\Http\Kernel::boot($argv[1]);
            echo (new ReflectionProperty($kernel, 'adminTtlHours'))->getValue($kernel);
            CHILD;
        $child = proc_open(
            [PHP_BINARY, '-r', $code, $this->paths->root],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
        );
        self::assertIsResource($child);
        fwrite($pipes[0], json_encode(array_intersect_key($_ENV, array_flip([
            'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        ])), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        try {
            $deadline = microtime(true) + self::WAIT_SECONDS;
            do {
                $waiting = $this->db->selectOne(
                    "SELECT ID FROM information_schema.PROCESSLIST
                     WHERE DB = ? AND ID <> CONNECTION_ID() AND INFO LIKE '%GET_LOCK%'",
                    [$this->database],
                );
                if ($waiting !== null) {
                    break;
                }
                usleep(self::POLL_MICROSECONDS);
            } while (microtime(true) < $deadline);
            self::assertNotNull($waiting, 'The second boot must wait for the migration lock');
            PendingMigrations::apply($this->db, $this->paths, new Settings($this->db));
            $this->settings->set(self::TTL, self::TTL_HOURS);
        } finally {
            $this->db->selectOne('SELECT RELEASE_LOCK(?)', [$lock]);
            $ttl = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            $exit = proc_close($child);
        }
        self::assertSame(0, $exit, $errors);
        self::assertSame((string) self::TTL_HOURS, $ttl);
    }

    private function selects(Connection $db): int
    {
        return (int) $db->selectOne("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
    }
}
