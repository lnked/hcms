<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Api\QueryEngine;
use Cms\Audit\AuditLogger;
use Cms\Auth\AuthContext;
use Cms\Content\ContentTypeRepository;
use Cms\Content\EntryService;
use Cms\Core\Paths;
use Cms\Database\Connection;
use Cms\Database\MigrationService;
use Cms\Database\SchemaDiff;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldService;
use Cms\Fields\FieldTypeRegistry;
use Cms\Fields\SqlTypeMapper;
use Cms\Http\Controllers\EntriesController;
use Cms\Http\Controllers\ResourcePackageController;
use Cms\Http\Request;
use Cms\Http\Response;
use Cms\Media\MediaService;
use Cms\Resources\EntryImportExportService;
use Cms\Resources\ExportFile;
use Cms\Resources\ResourceApiRepository;
use Cms\Resources\ResourceApiService;
use Cms\Resources\ResourcePackageService;
use Cms\Resources\ResourceRepository;
use Cms\Resources\ResourceService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ExportStreamTest extends TestCase
{
    private PDO $pdo;
    private Paths $paths;
    private QueryEngine $query;
    private EntriesController $entries;
    private ResourcePackageController $packages;
    private ResourcePackageService $service;

    protected function setUp(): void
    {
        $this->paths = new Paths(sys_get_temp_dir() . '/hcms-export-' . bin2hex(random_bytes(6)));
        mkdir($this->paths->media(), 0700, true);
        $this->pdo = new class ('sqlite::memory:') extends PDO {
            public array $reads = [];

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'res_posts') || str_contains($query, 'cms_media')) {
                    $this->reads[] = $query;
                }

                return parent::prepare($query, $options);
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec("CREATE TABLE cms_content_types (id INTEGER, slug, name, label, description, is_system);
            INSERT INTO cms_content_types VALUES (1, 'posts', 'posts', 'Posts', NULL, 0);
            CREATE TABLE cms_resources (id INTEGER, content_type_id, slug, endpoint, status, api_version, settings_json);
            INSERT INTO cms_resources VALUES (1, 1, 'posts', '/api/posts', 'published', 'v1', '{}');
            CREATE TABLE cms_fields (id, content_type_id INTEGER, name, type, sort_order, spec_json, created_at, updated_at);
            INSERT INTO cms_fields VALUES (1, 1, 'title', 'string', 0, '{}', NULL, NULL),
                (2, 1, 'cover', 'image', 1, '{}', NULL, NULL);
            CREATE TABLE cms_resource_apis (id, resource_id, slug);
            CREATE TABLE cms_audit_logs (user_id, action, entity_type, entity_id, metadata_json, ip, user_agent, created_at);
            CREATE TABLE cms_media (id INTEGER, disk_path, original_name, mime, size, width, height, created_at);
            INSERT INTO cms_media VALUES (1, 'source', 'ёж.png', 'image/png', 1, NULL, NULL, NULL);
            CREATE TABLE res_posts (id INTEGER PRIMARY KEY, title, cover, deleted_at)");
        $db = new Connection($this->pdo);
        $resources = new ResourceRepository($db);
        $types = new ContentTypeRepository($db);
        $fields = new FieldRepository($db);
        $registry = new FieldTypeRegistry();
        $audit = new AuditLogger($db);
        $this->query = new QueryEngine($db, $resources, $fields);
        $this->entries = new EntriesController(
            new EntryService($this->query, $resources),
            $audit,
            new EntryImportExportService($this->query),
        );
        $this->service = new ResourcePackageService(
            $resources,
            $types,
            new FieldService($db, $fields, $resources, $registry),
            new ResourceApiService($resources, new ResourceApiRepository($db), $fields),
            new ResourceService($db, $types, $resources),
            $this->query,
            new MediaService($db, $this->paths),
            new MigrationService($db, $resources, $fields, new SqlTypeMapper($registry), new SchemaDiff()),
        );
        $this->packages = new ResourcePackageController($this->service, $audit);
    }

    protected function tearDown(): void
    {
        if (is_file($this->paths->media() . '/source')) {
            unlink($this->paths->media() . '/source');
        }
        rmdir($this->paths->media());
        rmdir($this->paths->storage());
        rmdir($this->paths->root);
    }

    #[RunInSeparateProcess]
    public function testDownloadsKeepProjectionQuotingAndPackageFormatting(): void
    {
        self::assertSame("[]\n", $this->send($this->download($this->entries)));
        self::assertSame("id,createdAt,updatedAt\n", $this->send($this->download($this->entries, ['format' => 'csv'])));
        $this->pdo->exec("INSERT INTO res_posts VALUES (8, 'Мир, \"да\"', 1, NULL), (2, 'x', 1, NULL)");
        $fields = ['fields' => 'title,id,title'];
        $csv = $this->download($this->entries, $fields + ['format' => 'csv']);
        self::assertSame('attachment; filename="posts-entries.csv"', $csv->headers['Content-Disposition']);
        self::assertSame("title,id\nx,2\n\"Мир, \"\"да\"\"\",8\n", $this->send($csv));
        $json = $this->send($this->download($this->entries, $fields));
        self::assertSame([['title' => 'x', 'id' => 2], ['title' => 'Мир, "да"', 'id' => 8]], json_decode($json, true));
        self::assertSame($json, (new EntryImportExportService($this->query))->export('posts', 'json', ['title', 'id'])['body']);
        $bytes = random_bytes(65537);
        file_put_contents($this->paths->media() . '/source', $bytes);
        $response = $this->download($this->packages, ['includeData' => '1']);
        self::assertSame('attachment; filename="posts.cms-resource.json"', $response->headers['Content-Disposition']);
        $body = $this->send($response);
        $package = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->query->listAll('posts'), $package['entries']);
        self::assertCount(1, $package['media']);
        self::assertSame(base64_encode($bytes), $package['media'][0]['contentBase64']);
        self::assertSame(json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", $body);
        self::assertArrayNotHasKey('entries', json_decode($this->send($this->download($this->packages)), true));
    }

    public function testKeysetIgnoresNewIdsAndDoesNotSkipAfterDeletion(): void
    {
        $this->seed(221);
        $ids = [];
        foreach ($this->query->exportRows('posts') as $entry) {
            $ids[] = $entry['id'];
            if ($entry['id'] === 1) {
                $this->pdo->exec("DELETE FROM res_posts WHERE id = 1;
                    INSERT INTO res_posts VALUES (222, 'late', NULL, NULL)");
            }
        }
        self::assertSame(range(1, 221), $ids);
        self::assertGreaterThanOrEqual(3, \count($this->pdo->reads));
    }

    public function testPackageChecksOnlyIdsBeforeAnyDataOrMedia(): void
    {
        $this->seed(5001);
        $this->pdo->exec("UPDATE res_posts SET deleted_at = 'gone' WHERE id = 2");
        $body = $this->service->export(1, true)['body'];
        self::assertCount(5000, json_decode($body, true)['entries']);
        $this->pdo->exec('UPDATE res_posts SET deleted_at = NULL, cover = 1');
        $this->pdo->reads = [];
        $response = $this->download($this->packages, ['includeData' => '1']);
        self::assertSame(422, $response->status, $response->body);
        self::assertStringContainsString('5000 entries', $response->body);
        $sql = implode("\n", $this->pdo->reads);
        self::assertStringContainsString('LIMIT 5001', $sql);
        self::assertStringNotContainsString('SELECT *', $sql);
        self::assertStringNotContainsString('cms_media', $sql);
    }

    public function testActualBase64SizeIncludesJsonAndCleansUpOnOverflow(): void
    {
        $this->pdo->exec("INSERT INTO res_posts VALUES (1, '', 1, NULL)");
        $source = fopen($this->paths->media() . '/source', 'w+b');
        self::assertSame(0, \strlen($this->download($this->packages, ['includeData' => '1'])->body));
        $budget = ResourcePackageService::MAX_BYTES - \strlen($this->service->export(1, true)['body']);
        $padding = str_repeat('a', $budget % 4);
        $this->pdo->exec("UPDATE res_posts SET title = '$padding'");
        ftruncate($source, intdiv($budget, 4) * 3);
        $response = $this->download($this->packages, ['includeData' => '1']);
        self::assertSame(200, $response->status);
        self::assertSame('', $response->body);
        self::assertSame((string) ResourcePackageService::MAX_BYTES, $response->headers['Content-Length']);
        unset($response);
        $this->pdo->exec("UPDATE res_posts SET title = title || 'x'");
        $before = get_resources('stream');
        $response = $this->download($this->packages, ['includeData' => '1']);
        self::assertSame(422, $response->status);
        self::assertStringContainsString('50MB', $response->body);
        self::assertSame($before, get_resources('stream'));
        fclose($source);
    }

    public function testOversizedMediaIsRejectedBeforeTheFirstRead(): void
    {
        $source = tmpfile();
        ftruncate($source, 39 * 1024 * 1024);
        $file = new ExportFile('posts.json', 'application/json', ResourcePackageService::MAX_BYTES);
        $output = (new \ReflectionProperty($file, 'stream'))->getValue($file);
        $path = stream_get_meta_data($output)['uri'];
        try {
            (new \ReflectionMethod($this->service, 'writeBase64'))->invoke($this->service, $file, $source);
            self::fail('39 MiB should exceed the limit after base64 encoding');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('50MB', $error->getMessage());
            self::assertSame(0, ftell($source));
        } finally {
            fclose($source);
        }
        unset($file, $error);
        self::assertFileDoesNotExist($path);
    }

    public function testEncodingErrorDiscardsPartialDownload(): void
    {
        $this->pdo->exec("INSERT INTO res_posts VALUES (1, 'ok', NULL, NULL), (2, X'FF', NULL, NULL)");
        $before = get_resources('stream');
        $response = $this->download($this->entries);
        self::assertSame(422, $response->status);
        self::assertArrayNotHasKey('Content-Disposition', $response->headers);
        self::assertSame($before, get_resources('stream'));
    }

    private function seed(int $count): void
    {
        $this->pdo->exec("WITH RECURSIVE ids(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM ids WHERE i < $count)
            INSERT INTO res_posts SELECT i, 'title', NULL, NULL FROM ids");
    }

    private function download(EntriesController|ResourcePackageController $controller, array $query = []): Response
    {
        $request = new Request('GET', '/', $query, [], null, '', '', '');

        return $controller->export($request, new AuthContext(['type' => 'admin'], ['id' => 1]), 1);
    }

    private function send(Response $response): string
    {
        self::assertSame(200, $response->status, $response->body);
        self::assertSame('', $response->body);
        $stream = (new \ReflectionProperty(Response::class, 'stream'))->getValue($response);
        $path = stream_get_meta_data($stream)['uri'];
        ob_start();
        ob_start();
        $response->withHeaders(['X-Test' => '1'])->send();
        $bytes = ob_get_clean();
        self::assertFileDoesNotExist($path);
        self::assertSame((string) \strlen($bytes), $response->headers['Content-Length']);

        return $bytes;
    }
}
