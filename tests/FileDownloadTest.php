<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Audit\AuditLogger;
use Cms\Auth\AuthContext;
use Cms\Backup\BackupCloudOAuthService;
use Cms\Backup\BackupHttpClient;
use Cms\Backup\BackupRemoteSettings;
use Cms\Backup\DataBackupService;
use Cms\Backup\RemoteDriverFactory;
use Cms\Core\Paths;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\Http\BackupRoutes;
use Cms\Http\Controllers\BackupsController;
use Cms\Http\Controllers\MediaController;
use Cms\Http\Kernel;
use Cms\Http\Request;
use Cms\Http\Response;
use Cms\Http\Router;
use Cms\Media\MediaService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class FileDownloadTest extends TestCase
{
    private const ID = 'data-20260101T120000';

    private Paths $paths;
    private Connection $db;

    protected function setUp(): void
    {
        $this->paths = new Paths(sys_get_temp_dir() . '/hcms-download-' . bin2hex(random_bytes(6)));
        mkdir($this->paths->media(), 0700, true);
        mkdir($this->paths->storage() . '/backups');
        mkdir($this->paths->public());
        $pdo = new class ('sqlite::memory:') extends PDO {
            public int $reads = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT')) {
                    ++$this->reads;
                }

                return parent::prepare($query, $options);
            }
        };
        $pdo->exec('CREATE TABLE cms_media (id INTEGER, disk_path TEXT, original_name TEXT, mime TEXT)');
        $pdo->exec("INSERT INTO cms_media VALUES (1, 'source', 'cover.png', 'Image/PNG; charset=utf-8'),
            (2, 'source', 'icon.svg', 'image/svg+xml')");
        $this->db = new Connection($pdo);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->paths->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->paths->root);
    }

    #[RunInSeparateProcess]
    public function testBackupRequiresAdminContextAndStreamsOpenedFileThroughSecurityHeaders(): void
    {
        $zip = $this->paths->storage() . '/backups/' . self::ID . '.zip';
        $bytes = str_repeat("PK\0\xff", 70000);
        file_put_contents($zip, $bytes);
        self::assertSame(401, $this->backup(false)->status);
        $response = $this->backup();
        self::assertSame(200, $response->status);
        self::assertSame('application/zip', $response->headers['Content-Type']);
        self::assertSame('attachment; filename="' . self::ID . '.zip"', $response->headers['Content-Disposition']);
        self::assertSame((string) \strlen($bytes), $response->headers['Content-Length']);
        self::assertSame('', $response->body);
        unlink($zip);
        $this->assertSent($bytes, $response);
        self::assertSame(['.', '..'], scandir($this->paths->public()));
    }

    #[RunInSeparateProcess]
    public function testMediaUsesOneLookupPerRequestAndOnlyWarmsSafeFiles(): void
    {
        $bytes = "abc\0def";
        file_put_contents($this->paths->media() . '/source', $bytes);
        foreach (['/media/1/cover.png', '/media/1'] as $i => $path) {
            $response = $this->media($path, 1);
            self::assertSame($i + 1, $this->db->pdo()->reads);
            self::assertSame('image/png', $response->headers['Content-Type']);
            self::assertSame('7', $response->headers['Content-Length']);
            self::assertSame('public, max-age=86400', $response->headers['Cache-Control']);
            self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
            self::assertSame("inline; filename=\"cover.png\"; filename*=UTF-8''cover.png", $response->headers['Content-Disposition']);
            self::assertSame($bytes, file_get_contents($this->paths->publicMedia() . '/1/cover.png'));
            $this->assertSent($bytes, $response);
        }
        $svg = $this->media('/media/2', 2);
        self::assertStringStartsWith('attachment;', $svg->headers['Content-Disposition']);
        self::assertDirectoryDoesNotExist($this->paths->publicMedia() . '/2');
        $this->assertSent($bytes, $svg);
    }

    public function testMissingFilesReturnNotFound(): void
    {
        self::assertSame(404, $this->backup()->status);
        self::assertSame(404, $this->media('/media/1', 1)->status);
    }

    public function testUnreadableFilesFailBeforeDownloadHeadersOrCacheWarming(): void
    {
        $source = $this->paths->media() . '/source';
        $zip = $this->paths->storage() . '/backups/' . self::ID . '.zip';
        foreach ([$source, $zip] as $file) {
            file_put_contents($file, 'private');
            chmod($file, 0000);
        }
        if (is_readable($source)) {
            self::markTestSkipped('This user can read files with mode 0000');
        }
        foreach ([$this->backup(), $this->media('/media/1', 1)] as $response) {
            self::assertSame(500, $response->status);
            self::assertArrayNotHasKey('Content-Disposition', $response->headers);
            self::assertArrayNotHasKey('Content-Length', $response->headers);
        }
        self::assertDirectoryDoesNotExist($this->paths->publicMedia());
    }

    private function media(string $path, int $id): Response
    {
        $controller = new MediaController(new MediaService($this->db, $this->paths), new AuditLogger($this->db));

        return $controller->file(new Request('GET', $path, [], [], null, '', '', ''), $id);
    }

    private function backup(bool $authenticated = true): Response
    {
        $settings = new BackupRemoteSettings(new Settings($this->db));
        $http = new BackupHttpClient(120);
        $drivers = new RemoteDriverFactory($settings, $http, $this->paths);
        $router = new Router();
        BackupRoutes::register($router, new BackupsController(
            new DataBackupService($this->paths, $this->db, $settings, $drivers),
            $settings,
            new BackupCloudOAuthService($settings, $http, '', ''),
            $drivers,
            '',
            '/admin/api',
        ));
        $request = new Request('GET', '/admin/api/backups/' . self::ID . '/download', [], [], null, '', '', '');
        $match = $router->match($request);
        self::assertNotNull($match);
        self::assertFalse($match['route']->public);
        self::assertSame('admin', $match['route']->auth);
        $auth = $authenticated ? new AuthContext(['type' => 'admin'], ['role' => 'editor']) : null;

        return ($match['route']->handler)($request, $match['params'], $auth);
    }

    private function assertSent(string $bytes, Response $response): void
    {
        $response = (new ReflectionMethod(Kernel::class, 'withSecurityHeaders'))
            ->invoke(Kernel::boot($this->paths->root), $response->withHeaders(['X-Test' => 'yes']));
        self::assertSame('SAMEORIGIN', $response->headers['X-Frame-Options']);
        self::assertSame('yes', $response->headers['X-Test']);
        self::assertSame('', $response->body);
        ob_start();
        ob_start();
        $response->send();
        self::assertSame($bytes, ob_get_clean());
    }
}
