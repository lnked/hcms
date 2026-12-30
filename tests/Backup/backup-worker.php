<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Auth\AuthContext;
use Cms\Core\Paths;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\Http\Controllers\BackupsController;
use Cms\Http\Request;

use function fwrite as nativeWrite;
use function gmdate as nativeGmdate;

require \dirname(__DIR__, 2) . '/vendor/autoload.php';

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

final class BackupTestConnection
{
    /** @param array<string, mixed> $config */
    public static function connect(array $config): self
    {
        return new self();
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
        $_SERVER['argv'][] = '--push=dropbox';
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
$request = new Request('POST', '/admin/api/backups', [], [], $body, '', '', '');
$auth = new AuthContext(['type' => 'admin'], ['role' => 'owner']);
$id = 'data-' . gmdate('Ymd\THis');
$response = match ($argv[1]) {
    'download' => $controller->download($request, $auth, $id),
    'push' => $controller->push($request, $auth, $id),
    default => $controller->create($request, $auth),
};
echo $response->status . ' ' . $response->body . "\n";
if ($response->status === 202) {
    fgets(STDIN);
}
