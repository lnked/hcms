<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Api\PublicApiAuthorizer;
use Cms\Api\QueryEngine;
use Cms\Auth\AuthContext;
use Cms\Auth\TokenGrantRepository;
use Cms\Core\Exception\NotFoundException;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\Fields\FieldRepository;
use Cms\GraphQL\GraphQLSchemaFactory;
use Cms\GraphQL\GraphqlSettings;
use Cms\GraphQL\RelationExecutor;
use Cms\GraphQL\RelationLoader;
use Cms\Http\Controllers\GraphqlController;
use Cms\Http\Request;
use Cms\Resources\ResourceRepository;
use GraphQL\Executor\Executor;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ObjectType;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class GraphqlTest extends TestCase
{
    public function testTypeNames(): void
    {
        $this->assertSame('Articles', \Cms\GraphQL\TypeNames::object('articles'));
        $this->assertSame('article', \Cms\GraphQL\TypeNames::itemField('articles'));
        $this->assertSame('createArticles', \Cms\GraphQL\TypeNames::createField('articles'));
        $this->assertSame('author', \Cms\GraphQL\TypeNames::relationNest('author_id'));
        $this->assertSame('tags_entry', \Cms\GraphQL\TypeNames::relationNest('tags'));
    }

    public function testDisabledGraphqlReturns404(): void
    {
        $db = self::settingsDb(false);
        $controller = self::controller($db);
        $response = $controller->execute(
            new Request('POST', '/api/graphql', [], [], null, '{"query":"{ ping }"}', '127.0.0.1', 'test'),
            null,
        );
        $this->assertSame(404, $response->status);
    }

    public function testPlaygroundDisabledByDefaultWhenApiEnabled(): void
    {
        $db = self::settingsDb(true, false);
        $controller = self::controller($db);
        $response = $controller->playground(
            new Request('GET', '/api/graphql', [], [], null, '', '127.0.0.1', 'test'),
        );
        $this->assertSame(404, $response->status);
    }

    public function testPlaygroundEnabledServesHtml(): void
    {
        $db = self::settingsDb(true, true);
        $controller = self::controller($db);
        $response = $controller->playground(
            new Request('GET', '/api/graphql', [], [], null, '', '127.0.0.1', 'test'),
        );
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('graphiql', strtolower($response->body));
    }

    public function testLegacyGraphqlEnabledKeyStillWorks(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE cms_settings (`key` TEXT PRIMARY KEY, value_json TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE cms_content_types (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, is_system INTEGER)');
        $pdo->exec('CREATE TABLE cms_resources (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, slug TEXT, endpoint TEXT, status TEXT, settings_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_fields (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, type TEXT, sort_order INTEGER, spec_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_token_grants (
            id INTEGER PRIMARY KEY, token_id INTEGER, resource_id INTEGER,
            can_read INTEGER, can_create INTEGER, can_update INTEGER, can_delete INTEGER
        )');
        $db = new Connection($pdo);
        (new Settings($db))->set(GraphqlSettings::LEGACY_ENABLED_KEY, true);
        $this->assertTrue((new GraphqlSettings(new Settings($db)))->enabled());
    }

    public function testSchemaExposesResourceQueryFields(): void
    {
        $db = self::seedResourceDb();
        $factory = self::schemaFactory($db);
        $result = GraphQL::executeQuery(
            $factory->schema(),
            '{ __type(name: "Query") { fields { name } } }',
        )->toArray();

        $names = array_map(
            static fn (array $f): string => $f['name'],
            $result['data']['__type']['fields'] ?? [],
        );
        $this->assertContains('posts', $names);
        $this->assertContains('post', $names);
    }

    public function testSchemaExposesRelationNestField(): void
    {
        $db = self::seedResourceDb(withRelation: true);
        $factory = self::schemaFactory($db);
        $result = GraphQL::executeQuery(
            $factory->schema(),
            '{ __type(name: "Posts") { fields { name } } }',
        )->toArray();

        $names = array_map(
            static fn (array $f): string => $f['name'],
            $result['data']['__type']['fields'] ?? [],
        );
        $this->assertContains('author_id', $names);
        $this->assertContains('author', $names);
        $this->assertContains('title', $names);
    }

    public function testRelationDepthIsLocalToEachQueryPath(): void
    {
        $db = self::seedResourceDb(withTable: true);
        $db->execRaw(<<<'SQL'
            INSERT INTO cms_fields (id, content_type_id, name, type, sort_order, spec_json) VALUES
                (2, 1, 'parent_id', 'relation', 1, '{"config":{"cardinality":"manyToOne","relatedSlug":"posts"}}'),
                (3, 1, 'links', 'relation', 2, '{"config":{"cardinality":"manyToMany","relatedSlug":"posts"}}');
            ALTER TABLE res_posts ADD COLUMN parent_id INTEGER DEFAULT 1;
            CREATE TABLE res_posts_links (left_id INTEGER, right_id INTEGER);
            INSERT INTO res_posts_links VALUES (1, 1);
            SQL);

        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            <<<'GRAPHQL'
                {
                    item: post(id: 1) {
                        data: parent { parent { parent { ...boundary } } }
                        sibling: parent { id }
                    }
                    list: posts {
                        rows: data {
                            first: links_entry { parent { third: links_entry { ...boundary } } }
                        }
                    }
                }
                fragment boundary on Posts {
                    id
                    parent_id
                    links
                    parent { id }
                    links_entry { id }
                }
                GRAPHQL,
            contextValue: [],
        )->toArray();

        $boundary = ['id' => 1, 'parent_id' => 1, 'links' => [1], 'parent' => null, 'links_entry' => []];
        $this->assertSame(['data' => [
            'item' => [
                'data' => ['parent' => ['parent' => $boundary]],
                'sibling' => ['id' => 1],
            ],
            'list' => ['rows' => [['first' => [['parent' => ['third' => [$boundary]]]]]]],
        ]], $result);
    }

    public function testRelationsShareTargetReadsAndPreservePublicResults(): void
    {
        $db = self::relationDb();
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $body = json_encode([
            'query' => '{ posts(sort: "id") { data { author { name } links_entry { name } } } }',
        ], JSON_THROW_ON_ERROR);
        $response = self::controller($db)->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            null,
        );
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        $a = ['name' => 'Ada'];
        $b = ['name' => 'Ben'];
        $this->assertSame(['data' => ['posts' => ['data' => [
            ['author' => $b, 'links_entry' => [$a, $a, $b]],
            ['author' => $a, 'links_entry' => [$b]],
            ['author' => $b, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
        ]]]], $result);
        $this->assertSame([5], $log->batchSizes);
        $this->assertSame(2, $log->authorLookups, 'Authorize and resolve the target once each.');
    }

    /** @param class-string<\Throwable> $exception */
    #[TestWith(['{"id":4,"rotation":"90"}', \TypeError::class])]
    #[TestWith(['4', \PDOException::class])] // No cms_media table in this fixture.
    public function testSerializationFailureOnlyAffectsRelationsUsingThatEntry(
        string $photo,
        string $exception,
    ): void {
        $db = self::relationDb();
        $db->execRaw(<<<'SQL'
            INSERT INTO cms_fields VALUES (11, 2, 'photo', 'image', 1, '{}');
            ALTER TABLE res_authors ADD COLUMN photo TEXT;
            SQL);
        $db->execute('UPDATE res_authors SET photo = ? WHERE id = 1', [$photo]);
        $log = self::traceReads($db);
        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            '{ posts(sort: "id") { data { author { name } links_entry { name } } } }',
            contextValue: ['relations' => new RelationLoader()],
        )->toArray();

        $ben = ['name' => 'Ben'];
        $this->assertSame([
            ['author' => $ben, 'links_entry' => null],
            ['author' => null, 'links_entry' => [$ben]],
            ['author' => $ben, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
            ['author' => null, 'links_entry' => []],
        ], $result['data']['posts']['data']);
        $this->assertSame([['posts', 'data', 0, 'links_entry']], array_column($result['errors'], 'path'));
        $this->assertSame([5], $log->batchSizes);

        $query = new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db));
        $this->expectException($exception);
        $query->find('authors', 1, ['public' => true]);
    }

    public function testFailedTargetQueryPreservesSingleAndListErrorHandling(): void
    {
        $db = self::relationDb();
        $db->execRaw('ALTER TABLE res_authors RENAME TO unavailable_authors');
        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            '{ post(id: 1) { author { name } links_entry { name } } }',
            contextValue: ['relations' => new RelationLoader()],
        )->toArray();

        $this->assertSame(['author' => null, 'links_entry' => null], $result['data']['post']);
        $this->assertSame([['post', 'links_entry']], array_column($result['errors'], 'path'));
        $query = new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db));
        $this->expectException(\PDOException::class);
        $query->find('authors', 1, ['public' => true]);
    }

    public function testRootFailurePreservesSynchronousRelationDenials(): void
    {
        $db = self::relationDb();
        $db->execRaw("UPDATE cms_resources SET settings_json = '{}' WHERE id = 2");
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $response = self::controller($db)->execute(self::abortingRequest(), null);
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(401, $response->status);
        $this->assertSame([
            ['post', 'author'],
            ['post', 'links_entry'],
            ['posts'],
        ], array_column($result['errors'], 'path'));
        $this->assertSame(1, $log->authorLookups);
        $this->assertSame([], $log->batchSizes);
    }

    public function testCustomExecutorIsPreservedAndRunsOnceWithoutDeferredReads(): void
    {
        $db = self::relationDb();
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $previous = Executor::getImplementationFactory();
        $calls = 0;
        $custom = static function (mixed ...$args) use ($previous, &$calls): \GraphQL\Executor\ExecutorImplementation {
            ++$calls;

            return $previous(...$args);
        };
        Executor::setImplementationFactory($custom);
        try {
            $response = self::controller($db)->execute(self::abortingRequest(), null);
            $this->assertSame($custom, Executor::getImplementationFactory());
            $this->assertSame(1, $calls);
            $this->assertSame([1, 5], $log->batchSizes);
            $this->assertTrue(SyncPromiseQueue::isEmpty());
            $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([['posts']], array_column($result['errors'], 'path'));
        } finally {
            Executor::setImplementationFactory($previous);
        }
    }

    public function testSiblingRootListsShareOneBatch(): void
    {
        $db = self::relationDb();
        $log = self::traceReads($db);
        $result = RelationExecutor::execute(
            self::schemaFactory($db)->schema(),
            '{ first: posts { data { author { id } } } second: posts { data { author { id } } } }',
            [],
            null,
            null,
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertCount(6, $result['data']['first']['data']);
        $this->assertSame($result['data']['first'], $result['data']['second']);
        $this->assertSame([5], $log->batchSizes);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function completionFailures(): iterable
    {
        foreach (['sort', 'directive', 'overflow', 'same-list', 'meta', 'alias', 'schema'] as $failure) {
            yield $failure . ' unauthorized' => [401, 1, $failure];
            yield $failure . ' forbidden' => [403, 1, $failure];
            yield $failure . ' missing parent' => [200, 99, $failure];
        }
    }

    #[DataProvider('completionFailures')]
    public function testListErrorPreservesOnlyReachableNestedDenials(
        int $status,
        int $parentId,
        string $failure,
    ): void {
        $db = self::relationDb();
        $db->execRaw(<<<'SQL'
            UPDATE cms_resources SET settings_json = '{}' WHERE id = 2;
            INSERT INTO cms_fields VALUES (12, 1, 'parent_id', 'relation', 3, '{"config":{"relatedSlug":"posts"}}');
            ALTER TABLE res_posts ADD COLUMN parent_id INTEGER;
            SQL);
        $db->execute('UPDATE res_posts SET parent_id = ? WHERE id = 1', [$parentId]);
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $first = 'post(id: 1) { parent { author { id } } }';
        $list = 'posts(sort: "id") { data { parent { author { id } } } ';
        $directive = 'query ($show: Boolean = true) { ';
        $payload = match ($failure) {
            'meta' => [
                'query' => $directive . $list . ' meta { total @include(if: $show) } } }',
                'variables' => ['show' => null],
            ],
            'alias' => [
                'query' => $directive . $list . ' other: data { id @include(if: $show) } } }',
                'variables' => ['show' => null],
            ],
            'schema' => [
                'query' => $directive . $first . ' __schema { queryType @include(if: $show) { name } } }',
                'variables' => ['show' => null],
            ],
            'sort' => ['query' => '{ ' . $first . ' posts(sort: "invalidfield") { data { id } } }'],
            'directive' => [
                'query' => 'query ($show: Boolean = true) { ' . $first . ' posts { data @include(if: $show) { id } } }',
                'variables' => ['show' => null],
            ],
            'overflow' => ['query' => '{ ' . $first . ' posts(sort: "id") { data { id } } }'],
            'same-list' => ['query' => '{ posts(sort: "id") { data { id parent { author { id } } } } }'],
        };
        $overflow = $failure === 'overflow' || $failure === 'same-list';
        if ($overflow) {
            $db->execRaw('INSERT INTO res_posts (id) VALUES (2147483648)');
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $previous = Executor::getImplementationFactory();
        $response = self::controller($db)->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            $status === 403 ? new AuthContext(['type' => 'api', 'id' => 1], null) : null,
        );
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($previous, Executor::getImplementationFactory());
        $this->assertSame($status, $response->status);
        $listPath = match ($failure) {
            'meta' => ['posts', 'meta'],
            'alias' => ['posts', 'other', 0],
            'schema' => ['__schema'],
            'overflow', 'same-list' => ['posts', 'data', 6, 'id'],
            default => ['posts'],
        };
        $deniedPath = \in_array($failure, ['same-list', 'meta', 'alias'], true)
            ? ['posts', 'data', 0, 'parent', 'author']
            : ['post', 'parent', 'author'];
        $paths = $status === 200 ? [$listPath] : [$deniedPath, $listPath];
        $this->assertSame($paths, array_column($result['errors'], 'path'));
        $this->assertSame($status === 200 ? 0 : 1, $log->authorLookups);
        $this->assertSame([], $log->batchSizes);
    }

    #[TestWith(['links_entry { manager { id } } author { manager { id } }'])]
    #[TestWith(['author { manager { id } } links_entry { manager { id } }'])]
    public function testNestedBatchIsIndependentOfSiblingOrder(string $fields): void
    {
        $db = self::relationDb();
        $db->execRaw(<<<'SQL'
            INSERT INTO cms_fields VALUES (12, 2, 'manager_id', 'relation', 1, '{"config":{"relatedSlug":"authors"}}');
            ALTER TABLE res_authors ADD COLUMN manager_id INTEGER DEFAULT 1;
            SQL);
        $log = self::traceReads($db);
        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            '{ post(id: 1) { ' . $fields . ' } }',
            contextValue: ['relations' => new RelationLoader()],
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame(1, $result['data']['post']['author']['manager']['id']);
        $this->assertSame(1, $result['data']['post']['links_entry'][0]['manager']['id']);
        $this->assertSame([5, 1], $log->batchSizes);
    }

    public function testAbortedReadCannotRunDuringNextRequest(): void
    {
        $db = self::relationDb();
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $response = self::controller($db)->execute(self::abortingRequest(), null);
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([['posts']], array_column($result['errors'], 'path'));

        $this->assertSame([5], $log->batchSizes);
        $next = self::relationDb();
        (new GraphqlSettings(new Settings($next)))->setEnabled(true);
        $body = '{"query":"{ post(id: 1) { author { name } } }"}';
        $response = self::controller($next)->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            null,
        );
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Ben', $result['data']['post']['author']['name']);
        $this->assertSame([5], $log->batchSizes);
        $this->assertSame(2, $log->authorLookups);
    }

    public function testRepeatedAbortsReleaseOnlyTheirOwnPendingReads(): void
    {
        $db = self::relationDb();
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $controller = self::controller($db);
        $this->assertTrue(SyncPromiseQueue::isEmpty());
        for ($i = 0; $i < 3; ++$i) {
            $controller->execute(self::abortingRequest(), null);
            $this->assertTrue(SyncPromiseQueue::isEmpty());
        }

        $ran = false;
        SyncPromiseQueue::enqueue(static function () use (&$ran): void {
            $ran = true;
        });
        try {
            $controller->execute(self::abortingRequest(), null);
            $this->assertFalse($ran);
            $beforeDrain = $log->batchSizes;
        } finally {
            SyncPromiseQueue::run();
        }
        $this->assertTrue($ran);
        $this->assertSame($beforeDrain, $log->batchSizes);
    }

    public function testDirectExecutionWithoutLoaderLeavesNoDeferredReadsOnAbort(): void
    {
        $db = self::relationDb();
        $log = self::traceReads($db);
        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            '{ post(id: 1) { author { name } } posts(sort: "invalidfield") { data { id } } }',
            contextValue: [],
        )->toArray();

        $this->assertSame([['posts']], array_column($result['errors'], 'path'));
        $this->assertSame([1], $log->batchSizes);
        $this->assertTrue(SyncPromiseQueue::isEmpty());
    }

    private static function abortingRequest(): Request
    {
        $body = json_encode([
            'query' => '{ post(id: 1) { author { name } links_entry { id } } posts(sort: "invalidfield") { data { id } } }',
        ], JSON_THROW_ON_ERROR);

        return new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test');
    }

    #[TestWith([401, 'Unauthorized'])]
    #[TestWith([403, 'Forbidden'])]
    public function testDeniedRelationsShareAuthorizationAndReportEachPath(int $status, string $message): void
    {
        $db = self::relationDb();
        $db->execRaw("UPDATE cms_resources SET settings_json = '{}' WHERE id = 2");
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $log = self::traceReads($db);
        $body = json_encode([
            'query' => '{ posts(sort: "id") { data { author { id } links_entry { id } } } }',
        ], JSON_THROW_ON_ERROR);
        $response = self::controller($db)->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            $status === 401 ? null : new AuthContext(['type' => 'api', 'id' => 1], null),
        );
        $result = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($status, $response->status);
        $paths = [];
        foreach (range(0, 5) as $index) {
            $paths[] = ['posts', 'data', $index, 'author'];
            if ($index < 2) {
                $paths[] = ['posts', 'data', $index, 'links_entry'];
            }
        }
        $actualPaths = array_column($result['errors'], 'path');
        sort($actualPaths);
        $this->assertSame($paths, $actualPaths);
        $this->assertSame(array_fill(0, 8, $message), array_column($result['errors'], 'message'));
        $this->assertSame([], $log->batchSizes);
        $this->assertSame(1, $log->authorLookups);
        $this->assertSame($status === 401 ? 0 : 1, $log->grantLookups);
    }

    public function testBatchAndSingleReadsEnforceOwnershipAndFieldProjection(): void
    {
        $db = self::relationDb();
        $db->execRaw('ALTER TABLE res_authors ADD COLUMN created_by INTEGER DEFAULT 7');
        $db->execRaw('UPDATE res_authors SET created_by = 8 WHERE id = 2');
        $query = new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db));
        $options = [
            'public' => true,
            'ownCreatedBy' => 7,
            'fieldAcl' => ['name' => ['readable' => false]],
        ];
        $rows = $query->findMany('authors', [1, 2, 3, 4, 5], $options);
        foreach ([2, 3, 4, 5] as $id) {
            $this->assertNull($rows->get($id));
        }
        $entry = $rows->get(1);
        $this->assertNotNull($entry);
        $this->assertArrayNotHasKey('name', $entry);
        $this->assertSame($entry, $query->find('authors', 1, $options));
        $this->expectException(NotFoundException::class);
        $query->find('authors', 2, $options);
    }

    public function testLargeRelationUsesBoundedBatches(): void
    {
        $db = self::relationDb();
        $db->execRaw(<<<'SQL'
            WITH RECURSIVE ids(id) AS (VALUES (6) UNION ALL SELECT id + 1 FROM ids WHERE id < 501)
            INSERT INTO res_posts_links SELECT 1, id FROM ids;
            INSERT INTO res_authors VALUES (501, 'Last', 'published', NULL);
            SQL);
        $log = self::traceReads($db);
        $result = GraphQL::executeQuery(
            self::schemaFactory($db)->schema(),
            '{ post(id: 1) { links_entry { id } } }',
            contextValue: [],
        )->toArray();
        $this->assertSame([1, 1, 2, 501], array_column($result['data']['post']['links_entry'], 'id'));
        $this->assertSame([500, 1], $log->batchSizes);
    }

    public function testReusingDocumentAndSchemaRechecksDataAndAuthorization(): void
    {
        $db = self::relationDb();
        $schema = self::schemaFactory($db)->schema();
        $document = Parser::parse('{ post(id: 1) { author { name } links_entry { id } } }');
        $run = static fn (): array => GraphQL::executeQuery(
            $schema,
            $document,
            contextValue: ['relations' => new RelationLoader()],
        )->toArray();
        $this->assertSame('Ben', $run()['data']['post']['author']['name']);
        $db->execRaw("UPDATE res_authors SET name = 'Updated' WHERE id = 2");
        $this->assertSame('Updated', $run()['data']['post']['author']['name']);
        $db->execRaw(<<<'SQL'
            UPDATE cms_fields SET spec_json = '{"readable":false}' WHERE name = 'name';
            SQL);
        $this->assertSame(['name' => null], $run()['data']['post']['author']);
        $db->execRaw("UPDATE cms_resources SET settings_json = '{}' WHERE id = 2");
        $log = self::traceReads($db);
        $denied = $run();
        $this->assertSame(['Unauthorized', 'Unauthorized'], array_column($denied['errors'], 'message'));
        $this->assertSame(['author' => null, 'links_entry' => null], $denied['data']['post']);
        $this->assertSame([], $log->batchSizes);
    }

    public function testSequentialMutationsReadFreshRelatedEntries(): void
    {
        $db = self::seedResourceDb(withTable: true);
        $db->execRaw(<<<'SQL'
            UPDATE cms_resources SET settings_json = '{"public":{"read":true,"update":true}}';
            INSERT INTO cms_fields VALUES
                (2, 1, 'parent_id', 'relation', 1, '{"config":{"relatedSlug":"posts"}}');
            ALTER TABLE res_posts ADD COLUMN parent_id INTEGER DEFAULT 1;
            SQL);
        // QueryEngine::patch uses MySQL SHOW COLUMNS. Substitute only the write on SQLite.
        $schema = self::schemaFactory($db)->schema();
        $mutation = $schema->getMutationType();
        $this->assertInstanceOf(ObjectType::class, $mutation);
        $writes = [];
        $mutation->getField('updatePosts')->resolveFn = static function (mixed $root, array $args) use ($db, &$writes): array {
            $writes[] = $args['input']['title'];
            $db->execute('UPDATE res_posts SET title = ? WHERE id = 1', [$args['input']['title']]);
            $settings = ['public' => ['read' => $args['input']['title'] !== 'Private']];
            $db->execute('UPDATE cms_resources SET settings_json = ?', [json_encode($settings, JSON_THROW_ON_ERROR)]);

            return ['id' => 1, 'parent_id' => 1];
        };
        $previous = Executor::getImplementationFactory();
        $result = RelationExecutor::execute(
            $schema,
            <<<'GRAPHQL'
                mutation {
                    denied: updatePosts(id: 1, input: {title: "Private"}) { parent { title } }
                    a: updatePosts(id: 1, input: {title: "First"}) { parent { title } }
                    b: updatePosts(id: 1, input: {title: "Second"}) { parent { title } }
                }
                GRAPHQL,
            [],
            null,
            null,
        )->toArray();
        $this->assertSame($previous, Executor::getImplementationFactory());
        $this->assertSame(['Private', 'First', 'Second'], $writes);
        $this->assertSame(['Unauthorized'], array_column($result['errors'], 'message'));
        $this->assertSame([['denied', 'parent']], array_column($result['errors'], 'path'));
        $this->assertSame([
            'denied' => ['parent' => null],
            'a' => ['parent' => ['title' => 'First']],
            'b' => ['parent' => ['title' => 'Second']],
        ], $result['data']);
    }

    private static function relationDb(): Connection
    {
        $db = self::seedResourceDb(withRelation: true, withTable: true);
        $db->execRaw(<<<'SQL'
            UPDATE cms_resources SET settings_json = '{"public":{"read":true},"workflow":{"enabled":true}}' WHERE id = 2;
            INSERT INTO cms_fields VALUES
                (3, 1, 'links', 'relation', 2, '{"config":{"cardinality":"manyToMany","relatedSlug":"authors"}}');
            ALTER TABLE res_posts ADD COLUMN author_id INTEGER DEFAULT 2;
            INSERT INTO res_posts (id, author_id) VALUES (2, 1), (3, 2), (4, 3), (5, 4), (6, 5);
            CREATE TABLE res_posts_links (left_id INTEGER, right_id INTEGER);
            INSERT INTO res_posts_links VALUES (1, 2), (1, 1), (1, 1), (1, 3), (1, 4), (1, 5), (2, 2);
            CREATE TABLE res_authors (id INTEGER PRIMARY KEY, name TEXT, status TEXT, deleted_at TEXT);
            INSERT INTO res_authors VALUES (1, 'Ada', 'published', NULL), (2, 'Ben', 'published', NULL),
                (3, 'Draft', 'draft', NULL), (4, 'Deleted', 'published', '2026-01-01');
            SQL);

        return $db;
    }

    private static function traceReads(Connection $db): object
    {
        $log = new class () {
            /** @var list<int> */
            public array $batchSizes = [];
            public int $authorLookups = 0;
            public int $grantLookups = 0;
        };
        $db->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [GraphqlReadStatement::class, [$log]]);

        return $log;
    }

    public function testPublicReadListViaGraphql(): void
    {
        $db = self::seedResourceDb(withTable: true);
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $controller = self::controller($db);
        $body = json_encode([
            'query' => 'query { posts(limit: 10) { data { id title } meta { total } } }',
        ], JSON_THROW_ON_ERROR);
        $response = $controller->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            null,
        );
        $this->assertSame(200, $response->status);
        $payload = json_decode($response->body, true);
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('data', $payload);
        $this->assertSame(1, $payload['data']['posts']['meta']['total'] ?? null);
        $this->assertSame('Hello', $payload['data']['posts']['data'][0]['title'] ?? null);
    }

    public function testUnauthorizedWhenPublicReadDisabled(): void
    {
        $db = self::seedResourceDb(withTable: true, publicRead: false);
        (new GraphqlSettings(new Settings($db)))->setEnabled(true);
        $controller = self::controller($db);
        $body = json_encode([
            'query' => 'query { posts { data { id } } }',
        ], JSON_THROW_ON_ERROR);
        $response = $controller->execute(
            new Request('POST', '/api/graphql', [], [], null, $body, '127.0.0.1', 'test'),
            null,
        );
        $payload = json_decode($response->body, true);
        $this->assertIsArray($payload);
        $this->assertNotEmpty($payload['errors'] ?? []);
        $this->assertSame(401, $response->status);
    }

    private static function controller(Connection $db): GraphqlController
    {
        return new GraphqlController(self::schemaFactory($db), new Settings($db));
    }

    private static function schemaFactory(Connection $db): GraphQLSchemaFactory
    {
        $resources = new ResourceRepository($db);
        $fields = new FieldRepository($db);
        $grants = new TokenGrantRepository($db);
        $authorizer = new PublicApiAuthorizer($resources, $grants);
        $query = new QueryEngine($db, $resources, $fields);

        return new GraphQLSchemaFactory($resources, $fields, $query, $authorizer);
    }

    private static function settingsDb(bool $enabled, bool $playground = false): Connection
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE cms_settings (`key` TEXT PRIMARY KEY, value_json TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE cms_content_types (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, is_system INTEGER)');
        $pdo->exec('CREATE TABLE cms_resources (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, slug TEXT, endpoint TEXT, status TEXT, settings_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_fields (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, type TEXT, sort_order INTEGER, spec_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_token_grants (
            id INTEGER PRIMARY KEY, token_id INTEGER, resource_id INTEGER,
            can_read INTEGER, can_create INTEGER, can_update INTEGER, can_delete INTEGER
        )');
        $db = new Connection($pdo);
        $gql = new GraphqlSettings(new Settings($db));
        $gql->setEnabled($enabled);
        $gql->setPlayground($playground);

        return $db;
    }

    private static function seedResourceDb(
        bool $withRelation = false,
        bool $withTable = false,
        bool $publicRead = true,
    ): Connection {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE cms_settings (`key` TEXT PRIMARY KEY, value_json TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE cms_content_types (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, is_system INTEGER)');
        $pdo->exec('CREATE TABLE cms_resources (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, slug TEXT, endpoint TEXT, status TEXT, settings_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_fields (
            id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, type TEXT, sort_order INTEGER, spec_json TEXT
        )');
        $pdo->exec('CREATE TABLE cms_token_grants (
            id INTEGER PRIMARY KEY, token_id INTEGER, resource_id INTEGER,
            can_read INTEGER, can_create INTEGER, can_update INTEGER, can_delete INTEGER
        )');

        $pdo->exec("INSERT INTO cms_content_types (id, slug, label, is_system) VALUES (1, 'posts', 'Posts', 0)");
        if ($withRelation) {
            $pdo->exec("INSERT INTO cms_content_types (id, slug, label, is_system) VALUES (2, 'authors', 'Authors', 0)");
            $pdo->exec("INSERT INTO cms_resources (id, content_type_id, slug, endpoint, status, settings_json)
                VALUES (2, 2, 'authors', '/api/authors', 'published', '{\"apiEnabled\":true,\"public\":{\"read\":true}}')");
            $pdo->exec("INSERT INTO cms_fields (id, content_type_id, name, type, sort_order, spec_json) VALUES
                (10, 2, 'name', 'string', 0, '{\"readable\":true}')");
        }

        $public = $publicRead ? 'true' : 'false';
        $pdo->exec("INSERT INTO cms_resources (id, content_type_id, slug, endpoint, status, settings_json)
            VALUES (1, 1, 'posts', '/api/posts', 'published',
            '{\"apiEnabled\":true,\"public\":{\"read\":{$public}},\"pagination\":true,\"filtering\":true,\"search\":true,\"sorting\":true}')");
        $pdo->exec("INSERT INTO cms_fields (id, content_type_id, name, type, sort_order, spec_json) VALUES
            (1, 1, 'title', 'string', 0, '{\"readable\":true,\"writable\":true,\"required\":true}')");
        if ($withRelation) {
            $pdo->exec("INSERT INTO cms_fields (id, content_type_id, name, type, sort_order, spec_json) VALUES
                (2, 1, 'author_id', 'relation', 1,
                '{\"readable\":true,\"writable\":true,\"config\":{\"cardinality\":\"manyToOne\",\"relatedSlug\":\"authors\"}}')");
        }

        if ($withTable) {
            $pdo->exec('CREATE TABLE res_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT,
                created_at TEXT,
                updated_at TEXT,
                deleted_at TEXT
            )');
            $pdo->exec("INSERT INTO res_posts (id, title, created_at, updated_at, deleted_at)
                VALUES (1, 'Hello', '2026-01-01 00:00:00', '2026-01-01 00:00:00', NULL)");
        }

        return new Connection($pdo);
    }
}

final class GraphqlReadStatement extends PDOStatement
{
    protected function __construct(private readonly object $log)
    {
    }

    public function execute(?array $params = null): bool
    {
        if (str_contains($this->queryString, 'FROM `res_authors`')) {
            $this->log->batchSizes[] = \count($params ?? []);
        }
        if (($params['key'] ?? null) === 'authors') {
            ++$this->log->authorLookups;
        }
        if (str_contains($this->queryString, 'FROM cms_token_grants')) {
            ++$this->log->grantLookups;
        }

        return parent::execute($params);
    }
}
