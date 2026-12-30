<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Api\QueryEngine;
use Cms\Core\Exception\NotFoundException;
use Cms\Database\Connection;
use Cms\Fields\FieldRepository;
use Cms\Media\MediaRefService;
use Cms\Resources\ResourceApiRepository;
use Cms\Resources\ResourceRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AtomicEntryWriteTest extends TestCase
{
    private PDO $pdo;
    private QueryEngine $engine;
    private string $slug;
    private string $table;

    protected function setUp(): void
    {
        if (!getenv('CMS_TEST_DSN')) {
            self::markTestSkipped('Set CMS_TEST_DSN to run MySQL integration tests');
        }
        $this->slug = 'atomic_' . bin2hex(random_bytes(5));
        $this->table = $t = 'res_' . $this->slug;
        $this->pdo = $pdo = self::connect();
        $this->engine = self::engine($pdo, $this->slug);
        $pdo->exec("CREATE TABLE $t (id INT AUTO_INCREMENT PRIMARY KEY, title TEXT, cover JSON,
            created_at DATETIME, updated_at DATETIME, deleted_at DATETIME, created_by INT, updated_by INT) ENGINE=InnoDB");
        $pdo->exec("INSERT INTO $t (title, cover, created_by) VALUES ('old', JSON_OBJECT('id', 1), 7)");
        foreach (['tags', 'authors'] as $field) {
            $check = $field === 'authors' ? 'CHECK (right_id <> 3)' : '';
            $pdo->exec("CREATE TABLE {$t}_$field (left_id INT, right_id INT $check,
                PRIMARY KEY (left_id, right_id)) ENGINE=InnoDB");
            $pdo->exec("INSERT INTO {$t}_$field VALUES (1, 1)");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $t = $this->table;
            $this->pdo->exec("DROP TABLE IF EXISTS {$t}_authors, {$t}_tags, $t");
        }
    }

    private static function connect(?string $mediaTable = null): PDO
    {
        $pdo = new class ((string) getenv('CMS_TEST_DSN'), getenv('CMS_TEST_DB_USER') ?: 'root', getenv('CMS_TEST_DB_PASS') ?: '', [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]) extends PDO {
            public ?string $mediaTable = null;
            public int $deadlocksRemaining = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if ($this->deadlocksRemaining > 0 && str_starts_with($query, 'INSERT INTO cms_media_refs')) {
                    // InnoDB rolls the victim back before reporting the deadlock.
                    --$this->deadlocksRemaining;
                    $this->rollBack();
                    $error = new PDOException('Deadlock found');
                    $error->errorInfo = ['40001', 1213, $error->getMessage()];

                    throw $error;
                }
                if ($this->mediaTable !== null) {
                    $query = str_replace('FROM cms_media ', 'FROM ' . $this->mediaTable . ' ', $query);
                }

                return parent::prepare($query, $options);
            }
        };
        $pdo->mediaTable = $mediaTable;

        return $pdo;
    }

    private static function engine(PDO $pdo, string $slug): QueryEngine
    {
        // Keep metadata local to each connection. Only the randomly named InnoDB tables are shared.
        $pdo->exec("CREATE TEMPORARY TABLE cms_content_types AS SELECT 1 id, '$slug' slug, 'Posts' label, 0 is_system");
        $pdo->exec("CREATE TEMPORARY TABLE cms_resources AS SELECT 1 id, 1 content_type_id, '$slug' slug,
            '/api/$slug' endpoint, 'published' status, '{}' settings_json");
        $pdo->exec("CREATE TEMPORARY TABLE cms_resource_apis AS SELECT 1 id, 1 resource_id, 'write' slug, 1 enabled,
            '[\"POST\",\"PATCH\"]' methods_json, NULL fields_json, NULL joins_json, NULL settings_json");
        $pdo->exec('CREATE TEMPORARY TABLE cms_fields (id INT, content_type_id INT, name TEXT, type TEXT, sort_order INT, spec_json TEXT)');
        $pdo->exec("INSERT INTO cms_fields VALUES (1,1,'title','string',1,'{}'), (2,1,'cover','image',2,'{\"hidden\":true}'),
            (3,1,'tags','relation',3,'{\"config\":{\"cardinality\":\"manyToMany\"}}'),
            (4,1,'authors','relation',4,'{\"config\":{\"cardinality\":\"manyToMany\"}}')");
        $pdo->exec('CREATE TEMPORARY TABLE cms_media (id INT, parent_id INT, source_id INT)');
        $pdo->exec('INSERT INTO cms_media VALUES (1,NULL,NULL), (2,NULL,NULL), (3,NULL,NULL)');
        $pdo->exec('CREATE TEMPORARY TABLE cms_media_refs (media_id INT CHECK (media_id <> 2),
            resource_id INT, entry_id INT, field_name TEXT) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO cms_media_refs VALUES (1,1,1,'cover')");
        $db = new Connection($pdo);

        return new QueryEngine($db, new ResourceRepository($db), new FieldRepository($db), new ResourceApiRepository($db), new MediaRefService($db));
    }

    public static function writes(): iterable
    {
        yield ['create'];
        yield ['patch'];
        yield ['createCustom'];
        yield ['patchCustom'];
    }

    #[DataProvider('writes')]
    public function testFailureInSecondRelationRestoresEntireEntry(string $method): void
    {
        $args = [$this->slug];
        if (str_ends_with($method, 'Custom')) {
            $args[] = 'write';
        }
        if (str_starts_with($method, 'patch')) {
            $args[] = 1;
        }
        $args[] = ['title' => 'new', 'tags' => [4, 5], 'authors' => [2, 3]];
        $this->expectConstraintFailure(fn () => $this->engine->$method(...$args));
        $this->assertOriginalState();
    }

    public function testMediaFailureRollsBackRelationsAndParent(): void
    {
        $this->expectConstraintFailure(fn () => $this->engine->patch($this->slug, 1, [
            'title' => 'new', 'tags' => [4], 'authors' => [], 'cover' => 2,
        ]));
        $this->assertOriginalState();
    }

    public function testDeadlockRetriesWholeCreateAndPatch(): void
    {
        $this->pdo->deadlocksRemaining = 1;
        $entry = $this->engine->create($this->slug, ['title' => 'new', 'cover' => 1, 'tags' => [4]]);
        self::assertSame(0, $this->pdo->deadlocksRemaining);
        self::assertSame(2, $this->pdo->query("SELECT COUNT(*) FROM $this->table")->fetchColumn());
        self::assertSame([4], $entry['tags']);

        $this->pdo->deadlocksRemaining = 1;
        $entry = $this->engine->patch($this->slug, $entry['id'], ['title' => 'updated', 'tags' => [5], 'cover' => 3]);
        self::assertSame(0, $this->pdo->deadlocksRemaining);
        self::assertSame('updated', $entry['title']);
        self::assertSame([5], $entry['tags']);
        self::assertSame(3, $this->pdo->query('SELECT media_id FROM cms_media_refs WHERE entry_id = ' . $entry['id'])->fetchColumn());
    }

    public function testDeadlockRetriesAreBoundedAndNeverReplayCallerTransaction(): void
    {
        foreach ([false, true] as $external) {
            if ($external) {
                $this->pdo->beginTransaction();
            }
            $this->pdo->deadlocksRemaining = 4;
            try {
                $this->engine->patch($this->slug, 1, ['tags' => [4]]);
                self::fail('Expected deadlock');
            } catch (PDOException $e) {
                self::assertSame(1213, $e->errorInfo[1]);
            }
            self::assertSame($external ? 3 : 1, $this->pdo->deadlocksRemaining);
            self::assertFalse($this->pdo->inTransaction());
            $this->assertOriginalState();
        }
    }

    public function testCallerRetainsItsTransactionOnErrorAndSuccess(): void
    {
        $this->pdo->beginTransaction();
        $this->pdo->exec("UPDATE $this->table SET title = 'outer'");
        $this->expectConstraintFailure(fn () => $this->engine->patch($this->slug, 1, [
            'title' => 'new', 'tags' => [4], 'authors' => [3],
        ]));
        self::assertTrue($this->pdo->inTransaction());
        $this->assertOriginalState('outer');
        $this->engine->patch($this->slug, 1, ['tags' => []]);
        self::assertTrue($this->pdo->inTransaction());
        self::assertSame([], $this->ids('tags'));
        self::assertSame([1], $this->ids('authors'));
        $this->pdo->rollBack();
        $this->assertOriginalState();
    }

    public function testMissingActorColumnDoesNotImplicitlyCommitCaller(): void
    {
        $this->pdo->exec("ALTER TABLE $this->table DROP COLUMN updated_by");
        $this->pdo->beginTransaction();
        $this->pdo->exec("UPDATE $this->table SET title = 'outer'");
        try {
            $this->engine->patch($this->slug, 1, ['tags' => []], ['actorUserId' => 7]);
            self::fail('Missing column must not be added inside a caller transaction');
        } catch (\RuntimeException) {
            self::assertTrue($this->pdo->inTransaction());
        }
        $this->pdo->rollBack();
        $this->assertOriginalState();
        $this->engine->patch($this->slug, 1, ['tags' => []], ['actorUserId' => 7]);
        self::assertSame(7, $this->pdo->query("SELECT updated_by FROM $this->table")->fetchColumn());
    }

    public function testOwnershipCheckedAgainstLockedRow(): void
    {
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
        $this->assertOriginalState();
        self::connect()->exec("UPDATE $this->table SET created_by = 8");
        try {
            $this->engine->patch($this->slug, 1, ['tags' => []], ['ownCreatedBy' => 7]);
            self::fail('Stale owner must not be allowed to patch');
        } catch (NotFoundException) {
            $this->assertOriginalState();
        }
    }

    public function testRelationOnlyPatchUsesLatestMediaEvenWithOlderSnapshot(): void
    {
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->beginTransaction();
        $this->assertOriginalState();
        self::connect()->exec("UPDATE $this->table SET cover = JSON_OBJECT('id', 3)");
        $this->engine->patch($this->slug, 1, ['tags' => []]);
        self::assertSame(3, $this->pdo->query('SELECT media_id FROM cms_media_refs')->fetchColumn());
    }

    public function testRelationOnlyPatchResolvesMediaChainCreatedAfterSnapshot(): void
    {
        $media = $this->table . '_media';
        $this->pdo->exec("CREATE TABLE $media (id INT PRIMARY KEY, parent_id INT, source_id INT) ENGINE=InnoDB");
        try {
            $reader = self::connect($media);
            $engine = self::engine($reader, $this->slug);
            $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $reader->beginTransaction();
            self::assertSame(0, $reader->query("SELECT COUNT(*) FROM $media")->fetchColumn());

            $this->pdo->beginTransaction();
            $this->pdo->exec("INSERT INTO $media VALUES (4,NULL,NULL), (5,NULL,4), (6,5,NULL)");
            $this->pdo->exec("UPDATE $this->table SET cover = JSON_OBJECT('id', 6)");
            $this->pdo->commit();

            $refs = new MediaRefService(new Connection($reader));
            self::assertNull($refs->resolveLibraryRootId(6));
            $engine->patch($this->slug, 1, ['tags' => []]);
            self::assertSame([4], $reader->query('SELECT media_id FROM cms_media_refs')->fetchAll(PDO::FETCH_COLUMN));
            self::assertNull($refs->resolveLibraryRootId(6));
        } finally {
            if (isset($reader) && $reader->inTransaction()) {
                $reader->rollBack();
            }
            $this->pdo->exec("DROP TABLE $media");
        }
    }

    public static function runConcurrentPatch(string $slug): void
    {
        $pdo = self::connect();
        $engine = self::engine($pdo, $slug);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
        echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn() . PHP_EOL;
        $engine->patch($slug, 1, ['tags' => [6, 7], 'authors' => [8, 9]]);
    }

    public function testParallelRelationOnlyPatchesSerializeOnParent(): void
    {
        $this->pdo->beginTransaction();
        $this->engine->patch($this->slug, 1, ['tags' => [2, 4], 'authors' => [5]]);
        $process = proc_open([
            PHP_BINARY, '-r', 'require "vendor/autoload.php"; ' . self::class . '::runConcurrentPatch($argv[1]);', $this->slug,
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 2));
        self::assertIsResource($process);
        try {
            $id = (int) fgets($pipes[1]);
            $deadline = microtime(true) + 5;
            do {
                $sessions = $this->pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_UNIQUE);
                $sql = $sessions[$id]['Info'] ?? '';
                if (str_contains($sql, 'FOR UPDATE') || str_contains($sql, 'DELETE FROM')) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
        }
        self::assertStringContainsString('FOR UPDATE', $sql);
        self::assertSame([6, 7], $this->ids('tags'));
        self::assertSame([8, 9], $this->ids('authors'));
    }

    private function expectConstraintFailure(callable $write): void
    {
        try {
            $write();
            self::fail('Expected CHECK violation');
        } catch (PDOException $e) {
            self::assertContains($e->errorInfo[1], [3819, 4025]);
        }
    }

    private function assertOriginalState(string $title = 'old'): void
    {
        self::assertSame([['title' => $title, 'cover' => '1']], $this->pdo->query("SELECT title, JSON_UNQUOTE(JSON_EXTRACT(cover, '$.id')) AS cover FROM $this->table")->fetchAll());
        self::assertSame([1], $this->ids('tags'));
        self::assertSame([1], $this->ids('authors'));
        self::assertSame([1], $this->pdo->query('SELECT media_id FROM cms_media_refs')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function ids(string $field): array
    {
        return $this->pdo->query("SELECT right_id FROM {$this->table}_$field ORDER BY right_id")->fetchAll(PDO::FETCH_COLUMN);
    }
}
