<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Api\QueryEngine;
use Cms\Database\Connection;
use Cms\Fields\FieldRepository;
use Cms\Resources\ResourceApiRepository;
use Cms\Resources\ResourceRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryEngineBatchTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    private PDO $pdo;

    private QueryEngine $engine;

    protected function setUp(): void
    {
        $this->pdo = new class ('sqlite::memory:') extends PDO {
            /** @var list<string> */
            public array $queries = [];

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->queries[] = $query;

                return parent::prepare($query, $options);
            }
        };
        $this->queries = &$this->pdo->queries;
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE cms_locales (code TEXT, is_default INTEGER, enabled INTEGER);
            CREATE TABLE cms_content_types (id INTEGER, slug TEXT, label TEXT, is_system INTEGER);
            CREATE TABLE cms_resources (id INTEGER, content_type_id INTEGER, slug TEXT, endpoint TEXT,
                status TEXT, settings_json TEXT);
            CREATE TABLE cms_fields (id INTEGER, content_type_id INTEGER, name TEXT, type TEXT,
                sort_order INTEGER, spec_json TEXT);
            CREATE TABLE cms_resource_apis (id INTEGER, resource_id INTEGER, slug TEXT, enabled INTEGER,
                methods_json TEXT, fields_json TEXT, joins_json TEXT, settings_json TEXT);
            CREATE TABLE cms_media (id INTEGER, original_name TEXT, mime TEXT, size INTEGER,
                width INTEGER, height INTEGER, created_at TEXT);
            CREATE TABLE res_posts (id INTEGER PRIMARY KEY, cover TEXT, files TEXT, secret TEXT,
                created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE res_posts_tags (left_id INTEGER, right_id INTEGER);
            INSERT INTO cms_content_types VALUES (1, 'posts', 'Posts', 0);
            INSERT INTO cms_resources VALUES (1, 1, 'posts', '/api/posts', 'published', '{}');
            INSERT INTO cms_fields VALUES
                (1, 1, 'cover', 'image', 1, '{}'),
                (2, 1, 'tags', 'relation', 2, '{"config":{"cardinality":"manyToMany"}}'),
                (3, 1, 'secret', 'file', 3, '{"hidden":true}'),
                (4, 1, 'private_tags', 'relation', 4, '{"readable":false,"config":{"cardinality":"manyToMany"}}'),
                (5, 1, 'files', 'file', 5, '{"config":{"multiple":true}}');
            INSERT INTO cms_media VALUES (1, 'a.png', 'image/png', 10, 2, 3, 'today'),
                (2, 'b.png', 'image/png', 20, NULL, NULL, 'today');
            WITH RECURSIVE ids(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM ids WHERE i < 201)
                INSERT INTO res_posts (id, cover, secret) SELECT i, '1', '42' FROM ids;
            INSERT INTO res_posts_tags SELECT id, 1 FROM res_posts;
            SQL);
        $db = new Connection($this->pdo);
        $this->engine = new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db), new ResourceApiRepository($db));
    }

    /** @return list<array{int}> */
    public static function limits(): array
    {
        return [[1], [20], [100]];
    }

    #[DataProvider('limits')]
    public function testPublicListHasConstantQueryBudget(int $limit): void
    {
        $result = $this->engine->list('posts', ['limit' => (string) $limit], ['public' => true]);
        self::assertCount($limit, $result['data']);
        self::assertSame([1], $result['data'][$limit - 1]['tags']);
        self::assertSame('a.png', $result['data'][0]['cover']['media']['originalName']);
        self::assertLessThanOrEqual(7, \count($this->queries));
    }

    public function testAdminListPreservesMediaAndSortedRelations(): void
    {
        $this->pdo->exec(<<<'SQL'
            UPDATE res_posts SET files = '[{"id":2,"variants":{"small":1,"missing":9}},{"id":9},{"id":2}]';
            UPDATE res_posts SET cover = 'invalid' WHERE id = 1;
            UPDATE res_posts SET cover = '9' WHERE id = 2;
            DELETE FROM res_posts_tags WHERE left_id = 1;
            INSERT INTO res_posts_tags VALUES (2, 7), (2, 3);
            SQL);
        $rows = $this->engine->list('posts', ['limit' => '2'])['data'];
        $this->assertQueriesFor('cms_media', 1);
        $this->assertQueriesFor('res_posts_tags', 1);
        self::assertSame([], $rows[0]['tags']);
        self::assertSame([1, 3, 7], $rows[1]['tags']);
        self::assertNull($rows[0]['cover']);
        self::assertSame([2, 9, 2], array_column($rows[0]['files'], 'id'));
        self::assertSame('a.png', $rows[0]['files'][0]['variants']['small']['originalName']);
        self::assertSame(['id' => 9, 'url' => '/media/9/file.bin', 'fullUrl' => 'http://localhost/media/9/file.bin'], $rows[1]['cover']['media']);
        self::assertSame($rows[1]['cover']['media'], $rows[0]['files'][0]['variants']['missing']);
        self::assertSame([$this->engine->find('posts', 1), $this->engine->find('posts', 2)], $rows);
    }

    public function testInaccessibleFieldsAndEmptyPagesDoNotLoadReferences(): void
    {
        $deny = ['readable' => false];
        $rows = $this->engine->list('posts', [], ['fieldAcl' => ['cover' => $deny, 'tags' => $deny]])['data'];
        self::assertSame(['id', 'createdAt', 'updatedAt', 'createdById', 'updatedById', 'files'], array_keys($rows[0]));
        self::assertSame([], $this->engine->list('posts', ['page' => '99'])['data']);
        $this->assertQueriesFor('cms_media', 0);
        $this->assertQueriesFor('res_posts_', 0);
    }

    public function testCustomProjectionBatchesMediaIncludingJoinedRows(): void
    {
        $this->seedCustomJoin();
        $rows = $this->engine->listCustom('posts', 'cards', [])['data'];
        self::assertSame(['id', 'cover', 'related'], array_keys($rows[0]));
        self::assertSame($rows[0]['cover'], $rows[1]['related']['cover']);
        $this->assertQueriesFor('cms_media', 2);
        $this->assertQueriesFor('res_posts_', 0);
    }

    public function testCustomJoinOnlyLoadsMediaForLastExactMatchPerKey(): void
    {
        $this->seedCustomJoin();
        $this->pdo->exec(<<<'SQL'
            UPDATE res_posts SET cover = NULL WHERE id IN (21, 22);
            UPDATE res_posts SET code = 'ALPHA' WHERE id = 23;
            UPDATE res_posts SET reference = 'missing' WHERE id = 4;
            UPDATE cms_resource_apis SET fields_json = '["reference"]';
            SQL);

        $rows = $this->engine->listCustom('posts', 'cards', [])['data'];
        self::assertSame(['id' => 21, 'cover' => null], $rows[0]['related']);
        self::assertSame(['id' => 22, 'cover' => null], $rows[1]['related']);
        self::assertSame($rows[0]['related'], $rows[2]['related']);
        self::assertNull($rows[3]['related']);
        $this->assertQueriesFor('cms_media', 0);
    }

    private function seedCustomJoin(): void
    {
        $this->pdo->exec(<<<'SQL'
            ALTER TABLE res_posts ADD COLUMN reference TEXT;
            ALTER TABLE res_posts ADD COLUMN code TEXT COLLATE NOCASE;
            INSERT INTO cms_fields VALUES (6, 1, 'reference', 'string', 6, '{}'), (7, 1, 'code', 'string', 7, '{}');
            UPDATE res_posts SET reference = CASE WHEN id % 2 = 1 THEN 'alpha' ELSE 'beta' END;
            UPDATE res_posts SET code = reference WHERE id <= 22;
            INSERT INTO cms_resource_apis VALUES (1, 1, 'cards', 1, '["GET"]', '["cover"]',
                '[{"as":"related","relatedSlug":"posts","localField":"reference","foreignField":"code","fields":["cover"]}]', '{}');
            SQL);
    }

    public function testExportBatchesByPageAndPreservesOrder(): void
    {
        $rows = $this->engine->listAll('posts');
        self::assertSame(range(1, 201), array_column($rows, 'id'));
        self::assertSame([1], $rows[200]['tags']);
        $this->assertQueriesFor('cms_media', 3);
        $this->assertQueriesFor('res_posts_tags', 3);
    }

    private function assertQueriesFor(string $table, int $count): void
    {
        self::assertCount($count, array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, $table)));
    }
}
