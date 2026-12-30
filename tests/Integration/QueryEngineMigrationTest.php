<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Api\QueryEngine;
use Cms\Database\Connection;
use Cms\Database\MigrationService;
use Cms\Database\SchemaDiff;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldTypeRegistry;
use Cms\Fields\SqlTypeMapper;
use Cms\Resources\ResourceRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * MySQL integration tests for QueryEngine + MigrationService.
 * Skipped unless CMS_TEST_DSN is set, e.g.:
 *   CMS_TEST_DSN=mysql:host=127.0.0.1;port=3306;dbname=hcms_test CMS_TEST_DB_USER=root CMS_TEST_DB_PASS=
 */
final class QueryEngineMigrationTest extends TestCase
{
    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('CMS_TEST_DSN') ?: '';
        if ($dsn === '') {
            return;
        }
        $user = getenv('CMS_TEST_DB_USER') ?: 'root';
        $pass = getenv('CMS_TEST_DB_PASS') ?: '';
        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            self::markTestSkipped('Set CMS_TEST_DSN to run MySQL integration tests');
        }
    }

    public function testConnectionAlive(): void
    {
        $stmt = self::$pdo?->query('SELECT 1 AS ok');
        self::assertNotNull($stmt);
        $row = $stmt->fetch();
        self::assertSame(1, (int) ($row['ok'] ?? 0));
    }

    public function testQueryEngineConstructsAgainstLiveDb(): void
    {
        $db = $this->connection();
        $engine = new QueryEngine(
            $db,
            new ResourceRepository($db),
            new FieldRepository($db),
        );
        self::assertInstanceOf(QueryEngine::class, $engine);

        $migrations = new MigrationService(
            $db,
            new ResourceRepository($db),
            new FieldRepository($db),
            new SqlTypeMapper(new FieldTypeRegistry()),
            new SchemaDiff(),
        );
        self::assertInstanceOf(MigrationService::class, $migrations);
    }

    public function testBooleanCreateAndPatchInStrictMode(): void
    {
        $db = $this->connection();
        $db->execRaw("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'STRICT_TRANS_TABLES')");
        $db->execRaw('CREATE TEMPORARY TABLE cms_content_types (id INT, slug TEXT, label TEXT, is_system INT)');
        $db->execRaw('CREATE TEMPORARY TABLE cms_resources (
            id INT, content_type_id INT, slug TEXT, endpoint TEXT, status TEXT, settings_json TEXT
        )');
        $db->execRaw('CREATE TEMPORARY TABLE cms_fields (
            id INT, content_type_id INT, name TEXT, type TEXT, sort_order INT, spec_json TEXT
        )');
        $db->execRaw('CREATE TEMPORARY TABLE res_flags (
            id INT PRIMARY KEY AUTO_INCREMENT, active TINYINT(1) NULL, metadata TEXT,
            created_at DATETIME, updated_at DATETIME, deleted_at DATETIME, created_by INT, updated_by INT
        )');
        $db->execRaw("INSERT INTO cms_content_types VALUES (1, 'flags', 'Flags', 0)");
        $db->execRaw("INSERT INTO cms_resources VALUES (1, 1, 'flags', '/api/flags', 'published', '{}')");
        $db->execRaw("INSERT INTO cms_fields VALUES
            (1, 1, 'active', 'boolean', 0, '{\"nullable\":true}'),
            (2, 1, 'metadata', 'json', 1, '{}')");
        $engine = new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db));

        foreach ([[false, true], [true, null], [null, false]] as [$initial, $next]) {
            $entry = $engine->create('flags', ['active' => $initial, 'metadata' => ['hidden' => false]]);
            $id = (int) $entry['id'];
            $this->assertBooleanEntry($db, $engine, $id, $initial);
            $engine->patch('flags', $id, ['active' => $next]);
            $this->assertBooleanEntry($db, $engine, $id, $next);
        }
    }

    private function assertBooleanEntry(Connection $db, QueryEngine $engine, int $id, ?bool $value): void
    {
        $expected = $value === null ? null : (int) $value;
        $row = $db->selectOne('SELECT active, metadata FROM res_flags WHERE id = :id', ['id' => $id]);
        self::assertSame(['active' => $expected, 'metadata' => '{"hidden":false}'], $row);

        // Public JSON historically exposes MySQL TINYINT as 0/1 and keeps SQL NULL as null.
        $entry = $engine->find('flags', $id, ['public' => true]);
        self::assertArrayHasKey('active', $entry);
        self::assertSame($expected, $entry['active']);
    }

    private function connection(): Connection
    {
        $dsn = (string) getenv('CMS_TEST_DSN');
        $parts = [];
        foreach (explode(';', substr($dsn, \strlen('mysql:'))) as $chunk) {
            if ($chunk === '' || !str_contains($chunk, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $chunk, 2);
            $parts[$k] = $v;
        }

        return Connection::connect([
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'database' => $parts['dbname'] ?? 'hcms_test',
            'username' => getenv('CMS_TEST_DB_USER') ?: 'root',
            'password' => getenv('CMS_TEST_DB_PASS') ?: '',
            'charset' => 'utf8mb4',
        ]);
    }
}
