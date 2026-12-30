<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Auth\AuthContext;
use Cms\Core\Paths;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\Http\Controllers\BackupsController;
use Cms\Http\Request;

use function file_get_contents as nativeGetContents;
use function file_put_contents as nativePutContents;
use function fwrite as nativeWrite;
use function gmdate as nativeGmdate;
use function tempnam as nativeTempnam;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

if (is_file('group-mask')) {
    umask(0007);
} elseif (is_file('private-mask')) {
    umask(0077);
}

// These overrides exist only in the isolated worker, including the copy of cms.
function time(): int
{
    return (int) strtotime('2026-12-31 23:59:59 UTC');
}

function gmdate(string $format, ?int $timestamp = null): string
{
    return nativeGmdate($format, $timestamp ?? time());
}

/** @param resource $stream */
function fwrite($stream, string $data): int|false
{
    return is_file('short-write') ? \strlen($data) - 1 : nativeWrite($stream, $data);
}

if (is_file('fail-chmod')) {
    function chmod(string $path, int $permissions): bool
    {
        return false;
    }
}

function tempnam(string $directory, string $prefix): string|false
{
    return is_file('fail-tempnam') ? false : nativeTempnam($directory, $prefix);
}

function file_get_contents(string $path): string|false
{
    $data = nativeGetContents($path);
    if (is_file('replace-directory') && str_ends_with($path, '/manifest.json')) {
        $dir = \dirname($path);
        rename($dir, 'displaced');
        mkdir($dir);
        touch($dir . '/other-owner');
    }

    return $data;
}

function file_put_contents(string $path, string $data): int|false
{
    if (is_file('uploads.log')) {
        if (is_file('short-manifest') && !str_ends_with($path, '/backup-status.json')) {
            return nativePutContents($path, substr($data, 0, -1));
        }
        if (is_file('fail-next-status') && str_contains($data, '"step":"push:google"')) {
            return false;
        }
        if (is_file('fail-done') && str_contains($data, '"state":"done"')) {
            return false;
        }
    }

    return nativePutContents($path, $data);
}

final class BackupTestConnection
{
    /** @param array<string, mixed> $config */
    public static function connect(array $config): self
    {
        return new self();
    }

    public function pdo(): \PDO
    {
        touch('restore-sql-started');
        if (is_file('accept-sql')) {
            return new class () extends \PDO {
                public function __construct()
                {
                }

                public function exec(string $statement): int|false
                {
                    nativePutContents('restored.sql', $statement . "\n", FILE_APPEND);

                    return 0;
                }
            };
        }

        throw new \RuntimeException('Test database boundary reached');
    }

    /** @return list<array<string, mixed>> */
    public function select(string $sql): array
    {
        if (is_file('pause-dump')) {
            echo "dump\n";
            fgets(STDIN);
        }
        if (is_file('break-zip')) {
            mkdir('storage/backups/data-' . gmdate('Ymd\THis') . '.zip');
        }

        return [];
    }

    /** @return array<string, string> */
    public function selectOne(string $sql): array
    {
        if (is_file('keep-two')) {
            return ['value_json' => '{"retention":2}'];
        }

        return ['value_json' => is_file('keep-one') ? '{"retention":1}' : '{}'];
    }
}

$push = is_file('invalid-utf8') || is_file('upload');
class_alias(\Cms\Tests\Backup\BackupTestDriverFactory::class, RemoteDriverFactory::class);
class_alias(BackupTestConnection::class, Connection::class);
if ($argv[1] === 'cli') {
    $_SERVER['argv'] = ['cms', 'backup:create'];
    if ($push) {
        $_SERVER['argv'][] = is_file('fail-next-status') ? '--push=dropbox,google' : '--push=dropbox';
    }
    require getcwd() . '/cms';
}

$paths = new Paths((string) getcwd());
$db = new Connection();
$remote = new BackupRemoteSettings(new Settings($db));
$http = new BackupHttpClient();
$drivers = new RemoteDriverFactory($remote, $http, $paths);
$service = new DataBackupService($paths, $db, $remote, $drivers);
$controller = new BackupsController(
    $service,
    $remote,
    new BackupCloudOAuthService($remote, $http, '', ''),
    $drivers,
    '',
    '/admin/api',
);
$body = $push ? ['pushTo' => ['dropbox']] : ['to' => 'dropbox'];
if ($argv[1] === 'restore') {
    $body = ['confirm' => true];
}
$request = new Request('POST', '/admin/api/backups', [], [], $body, '', '', '');
$auth = new AuthContext(['type' => 'admin'], ['role' => 'owner']);
$id = 'data-' . gmdate('Ymd\THis');
$response = match ($argv[1]) {
    'download' => $controller->download($request, $auth, $id),
    'safety-download' => $controller->download($request, $auth, 'data-pre-restore-' . gmdate('Ymd\THis')),
    'list' => $controller->list($request, $auth),
    'status' => $controller->status($request, $auth),
    'restore' => $controller->restore($request, $auth, $id),
    'push' => $controller->push($request, $auth, $id),
    default => $controller->create($request, $auth),
};
echo $response->status . ' ' . $response->body . "\n";
if ($response->status === 202) {
    fgets(STDIN);
}
