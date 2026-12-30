<?php

declare(strict_types=1);

function verify(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function request(string $query = '', int $code = 200): string
{
    $options = ['ignore_errors' => true, 'timeout' => 65];
    if ($query === '?action=test-connection') {
        $options += ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => '{"database":{"host":"127.0.0.1","port":1}}'];
    }
    $context = stream_context_create(['http' => $options]);
    $stream = fopen('http://127.0.0.1:18734/install.php' . $query, 'r', false, $context);
    $headers = stream_get_meta_data($stream)['wrapper_data'];
    $body = stream_get_contents($stream);
    fclose($stream);
    verify(is_string($body) && str_contains($headers[0], " $code "), $headers[0] . ' ' . $query);

    return $body;
}

$target = $argv[1];
$site = realpath($argv[2]);
$hasSource = is_file($site . '/public_html/src/bootstrap.php');
$status = json_decode(request('?action=status'), true, 512, JSON_THROW_ON_ERROR);
$report = $status['requirements'];
$checks = $report['checks'];
$details = $report['details'];
if ($target === 'installed') {
    verify($status['installed'] && !str_contains(json_encode($status, JSON_UNESCAPED_SLASHES), $site), 'Disclosed an installed path');
    verify(str_contains(request('?action=download', 403), 'INSTALLED'), 'Lock ignored');
    echo "installed OK\n";
    exit;
}
verify($hasSource === $status['srcReady'], 'Unexpected source state');
if (!$hasSource) {
    file_put_contents($site . '/before', json_encode($report, JSON_THROW_ON_ERROR));
} elseif (!in_array($target, ['destination', 'readonly', 'offline', 'no-json', 'no-executable'], true)) {
    verify(file_get_contents($site . '/before') === json_encode($report, JSON_THROW_ON_ERROR), 'Changed after src download');
}
switch ($target) {
    case 'no-json':
        $version = "v1\"\\\tтест";
        file_put_contents($site . '/public_html/VERSION', $version);
        $retry = json_decode(request('?action=status'), true, 512, JSON_THROW_ON_ERROR);
        verify($retry['version'] === $version, 'Broken JSON string escaping');
        verify(!$checks['json'] && $details['json']['severity'] === 'required'
            && str_contains($details['json']['remediation']['hosting'], 'json_encode'), 'Missing JSON diagnostic');
        break;
    case 'no-executable':
        verify($checks['writable'], 'Cannot check directory traversal');
        break;
    case 'minimal':
        verify(!$checks['pdo_mysql'] && !$checks['zip'], 'Expected minimal PHP');
        break;
    case 'no-zip':
        verify($checks['pdo_mysql'] && !$checks['zip'], 'Expected missing zip');
        break;
    case 'old-php':
        $page = request('', 422);
        verify(!$checks['php'] && str_contains($page, 'apt install') && !str_contains($page, 'btnDownload'), 'Expected PHP upgrade screen');
        break;
    case 'destination':
        verify(!$checks['writable'] && in_array($site . '/storage', $details['writable']['paths'], true), 'Missing destination storage path');
        break;
    case 'readonly':
        verify(!$checks['writable'] && in_array($site, $details['writable']['paths'], true)
            && in_array($site . '/public_html/storage', $details['writable']['paths'], true), 'Wrong blocked paths');
        break;
    case 'offline':
        verify(!$checks['http'], 'Unexpected download transport');
        break;
    case 'no-gd':
        verify(!$details['gd']['ok'] && !$details['fileinfo']['ok'] && $details['http']['actual'] === 'HTTPS streams', 'Expected shared hosting');
        if ($hasSource) {
            require $site . '/public_html/src/autoload.php';
            try {
                (new Cms\Media\ImageProcessor())->optimize('unused.png', 75);

                throw new RuntimeException('Image processing unexpectedly succeeded');
            } catch (InvalidArgumentException $e) {
                verify(str_contains($e->getMessage(), 'gd'), 'Expected a GD validation error');
            }
        }
        break;
    case 'full':
        foreach ($details as $row) {
            verify($row['ok'], $row['id']);
        }
        break;
}
$ready = in_array($target, ['no-gd', 'full', 'local', 'no-executable'], true);
verify($ready === $report['ok'], 'Wrong readiness for ' . $target);
if (!$ready) {
    foreach (['download', 'complete'] as $action) {
        $failure = json_decode(request('?action=' . $action, 422), true, 512, JSON_THROW_ON_ERROR);
        verify($failure['error']['code'] === 'REQUIREMENTS_FAILED', $action);
    }
} elseif (!$hasSource && getenv('HCMS_TEST_OFFLINE') === '1') {
    // Only in the Docker matrix, where --network none guarantees this cannot download anything.
    verify(str_contains(request('?action=download', 400), 'Download failed'), 'Missing network diagnostic');
} elseif ($hasSource) {
    verify(str_contains(request(), 'Check again'), 'Missing retry');
    verify(str_contains(request('?action=test-connection', 400), 'Database connection failed'), 'No DB diagnostic');
    verify(!file_exists($site . '/public_html/storage/installed.lock'), 'Installation unexpectedly started');
}
echo $target . ($hasSource ? ' with src' : ' standalone') . " OK\n";
