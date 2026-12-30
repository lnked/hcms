<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Audit\AuditLogger;
use Cms\Auth\AuthContext;
use Cms\Core\FileCache;
use Cms\Core\MetadataCache;
use Cms\Database\Connection;
use Cms\Database\MigrationService;
use Cms\Database\SchemaDiff;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldTypeRegistry;
use Cms\Fields\SqlTypeMapper;
use Cms\Http\Controllers\MigrationController;
use Cms\Http\Request;
use Cms\Resources\ResourceRepository;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class MigrationPreflightTest extends TestCase
{
    private Connection $db;
    private MigrationService $service;
    private MetadataCache $cache;
    private string $database;
    private string $cacheDir;

    protected function setUp(): void
    {
        $dsn = getenv('CMS_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set CMS_TEST_DSN to run MySQL integration tests');
        }
        $pdo = new PDO($dsn, getenv('CMS_TEST_DB_USER') ?: 'root', getenv('CMS_TEST_DB_PASS') ?: '', [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db = new Connection($pdo);
        $name = 'hcms_preflight_' . bin2hex(random_bytes(8));
        $this->db->execRaw("CREATE DATABASE `$name`");
        $this->database = $name;
        $this->db->execRaw("USE `$name`");
        $this->db->execRaw((string) file_get_contents(__DIR__ . '/../../database/migrations/001_cms_foundation.sql'));
        $this->cacheDir = sys_get_temp_dir() . '/' . $name;
        $this->cache = new MetadataCache(new FileCache($this->cacheDir));
        $this->service = new MigrationService(
            $this->db,
            new ResourceRepository($this->db),
            new FieldRepository($this->db),
            new SqlTypeMapper(new FieldTypeRegistry()),
            new SchemaDiff(),
            $this->cache,
        );
        $this->db->execRaw("INSERT INTO cms_content_types (name, slug, label, created_at, updated_at)
                            VALUES ('news', 'news', 'News', NOW(), NOW())");
        $this->db->execRaw("INSERT INTO cms_resources (content_type_id, slug, endpoint, settings_json, created_at, updated_at)
                            VALUES (1, 'news', '/api/news', '{}', NOW(), NOW())");
        $this->fields(['a' => 'string', 'b' => 'string', 'tags' => 'relation']);
        $this->service->applyForResource(1);
        $this->cache->setOpenApi(['version' => 1]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->db->execRaw("DROP DATABASE `{$this->database}`");
        }
        if (isset($this->cache)) {
            $this->cache->flush();
            rmdir($this->cacheDir);
        }
    }

    public function testFieldDropIsRejectedBeforeColumnAndSystemRepairs(): void
    {
        $this->db->execRaw("INSERT INTO res_news (b, created_at, updated_at) VALUES ('keep', NOW(), NOW())");
        $this->db->execRaw('ALTER TABLE res_news DROP COLUMN deleted_at, DROP COLUMN created_by, ADD KEY idx_a (a)');
        $this->db->execRaw("UPDATE cms_resources SET settings_json = '{\"workflow\":{\"enabled\":true}}'");
        $this->fields(['a' => 'string', 'c' => 'string', 'links' => 'relation']);
        $this->assertRejected('drop_field');
        $this->assertRejected('drop_field');
        $result = $this->service->applyForResource(1, ['confirmDestructive' => true]);
        self::assertSame([
            'add_system_column', 'add_system_column', 'add_system_column',
            'drop_index', 'add_field', 'drop_field', 'create_m2m_join', 'drop_m2m_join',
        ], array_column($result['operations'], 'op'));
        self::assertSame(2, $result['version']);
        self::assertNull($this->cache->getOpenApi());
        self::assertSame(['a', 'c'], array_column($this->service->describeTable('res_news'), 'name'));
        self::assertFalse($this->service->tableExists('res_news_tags'));
        self::assertTrue($this->service->tableExists('res_news_links'));
        self::assertSame([], $this->service->applyForResource(1)['operations']);
    }

    public function testTypeChangeIsRejectedBeforeAddAndCanBeReverted(): void
    {
        $this->fields(['c' => 'string', 'b' => 'text', 'a' => 'string', 'tags' => 'relation']);
        $this->assertRejected('change_type');
        $this->fields(['a' => 'string', 'b' => 'string', 'tags' => 'relation']);
        self::assertSame([], $this->service->applyForResource(1)['operations']);
    }

    public function testJoinDropIsRejectedBeforeColumnOrJoinCreation(): void
    {
        $this->fields(['a' => 'string', 'b' => 'string', 'c' => 'string', 'links' => 'relation']);
        $this->assertRejected('drop_m2m_join res_news_tags');
        $this->db->execRaw('DROP TABLE res_news');
        $this->assertRejected('drop_m2m_join res_news_tags');
    }

    public function testNumericSuffixCannotBelongToShorterSlug(): void
    {
        $this->db->execRaw("UPDATE cms_content_types SET slug = 'news_2024' WHERE id = 1");
        $this->db->execRaw("INSERT INTO cms_content_types (name, slug, label, created_at, updated_at)
                            VALUES ('news', 'news', 'News', NOW(), NOW())");
        $this->db->execRaw('RENAME TABLE res_news TO res_news_2024, res_news_tags TO res_news_2024_tags');
        $this->db->execRaw('INSERT INTO res_news_2024_tags VALUES (1, 2)');
        $this->fields(['a' => 'string', 'b' => 'string']);

        $controller = new MigrationController($this->service, new AuditLogger($this->db));
        $request = new Request('POST', '/admin/api/resources/1/migrate', [], [], [], '', '127.0.0.1', '');
        $response = $controller->apply($request, new AuthContext(['type' => 'admin'], ['id' => 1]), 1);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('drop_m2m_join res_news_2024_tags', $response->body);
        self::assertCount(1, $this->db->select('SELECT * FROM res_news_2024_tags'));

        $this->service->applyForResource(1, ['confirmDestructive' => true]);
        self::assertFalse($this->service->tableExists('res_news_2024_tags'));
        $this->fields(['a' => 'string', 'b' => 'string', 'tags' => 'relation']);
        $this->service->applyForResource(1);
        self::assertSame([], $this->db->select('SELECT * FROM res_news_2024_tags'));
    }

    public function testConfirmedMigrationPreservesOtherOwnersJoins(): void
    {
        $this->fields(['a' => 'string', 'b' => 'string', 'tags' => 'relation', 'us_tags' => 'relation']);
        $this->service->applyForResource(1);
        $this->db->execRaw("INSERT INTO cms_content_types (name, slug, label, created_at, updated_at)
                            VALUES ('news_us', 'news_us', 'US News', NOW(), NOW())");
        $this->db->execRaw("INSERT INTO cms_fields (content_type_id, name, type, sort_order, spec_json, created_at, updated_at)
                            VALUES (2, 'tags', 'relation', 0, '{\"config\":{\"cardinality\":\"manyToMany\"}}', NOW(), NOW())");
        $this->db->execRaw('CREATE TABLE res_newsx_tags LIKE res_news_tags');
        $this->db->execRaw('CREATE TABLE res_news_2024_tags LIKE res_news_tags');
        $this->fields(['a' => 'string', 'b' => 'string']);
        $result = $this->service->applyForResource(1, ['confirmDestructive' => true]);
        self::assertSame([['op' => 'drop_m2m_join', 'table' => 'res_news_tags']], $result['operations']);
        self::assertTrue($this->service->tableExists('res_news_us_tags'));
        self::assertTrue($this->service->tableExists('res_newsx_tags'));
        self::assertTrue($this->service->tableExists('res_news_2024_tags'));
    }

    /** @param array<string, string> $fields */
    private function fields(array $fields): void
    {
        $this->db->execRaw('DELETE FROM cms_fields WHERE content_type_id = 1');
        $repository = new FieldRepository($this->db);
        foreach ($fields as $name => $type) {
            $repository->create([
                'content_type_id' => 1,
                'name' => $name,
                'type' => $type,
                'sort_order' => 0,
                'spec' => $type === 'relation' ? ['config' => ['cardinality' => 'manyToMany']] : [],
            ]);
        }
    }

    private function assertRejected(string $reason): void
    {
        $before = $this->snapshot();
        try {
            $this->service->applyForResource(1);
            self::fail('Expected destructive migration to be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Destructive migration requires confirmDestructive=true: ' . $reason, $e->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $tables = [];
        foreach ($this->db->select("SHOW TABLES LIKE 'res_%'") as $row) {
            $name = reset($row);
            $tables[$name] = $this->db->selectOne("SHOW CREATE TABLE `$name`");
        }

        return [
            'tables' => $tables,
            'rows' => isset($tables['res_news']) ? $this->db->select('SELECT * FROM res_news') : [],
            'resource' => $this->db->selectOne('SELECT * FROM cms_resources'),
            'revisions' => $this->db->select('SELECT * FROM cms_schema_revisions'),
            'cache' => $this->cache->getOpenApi(),
        ];
    }
}
