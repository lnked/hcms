<?php

declare(strict_types=1);

// BEGIN generated RequirementsChecker — php scripts/sync-installer.php
final class RequirementsChecker
{
    public const MIN_PHP = '8.3.0';

    public static function isWebRoot(string $name): bool
    {
        return in_array($name, ['public', 'public_html', 'www', 'htdocs'], true);
    }

    public static function hasCurl(): bool
    {
        return function_exists('curl_init') && function_exists('curl_setopt_array')
            && function_exists('curl_exec') && function_exists('curl_getinfo');
    }

    /**
     * Common operations used by ImageProcessor, independent of the source codec.
     * Palette conversion is optional. PHP releases GdImage objects automatically.
     */
    public static function missingGdFunction(): ?string
    {
        foreach ([
            'imagecreatetruecolor', 'getimagesize', 'imagesx', 'imagesy',
            'imagealphablending', 'imagesavealpha', 'imagecolorallocatealpha', 'imagefilledrectangle',
            'imagecopy', 'imagecopyresampled', 'imagerotate', 'imageflip',
            'ob_start', 'ob_get_clean',
        ] as $function) {
            if (!function_exists($function)) {
                return $function;
            }
        }

        return null;
    }

    /** Storage formats must also be readable when generating new variants. */
    public static function supportsImageFormat(string $format): bool
    {
        return self::missingGdFunction() === null
            && function_exists('image' . $format)
            && function_exists('imagecreatefrom' . $format);
    }

    public static function hasClass(string $class): bool
    {
        // PHP 8.3 can leave a disabled internal class registered without usable methods.
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_classes'))));

        return class_exists($class, false) && !in_array(strtolower($class), $disabled, true);
    }

    /** @return array<string, mixed> */
    public static function check(string $root, ?string $projectRoot = null): array
    {
        $directories = [$root];
        // Status can only infer the destination. The layout step knows the
        // actual project root, including custom document-root names.
        if ($projectRoot !== null || self::isWebRoot(basename($root))) {
            $directories[] = $projectRoot ?? dirname($root);
        }
        // scripts/release.sh ships a .gitkeep in each of these directories.
        // A merge may need to replace those files on either side of the move.
        $roots = $directories;
        foreach ($roots as $base) {
            foreach (['/storage', '/storage/cache', '/storage/logs', '/storage/uploads'] as $suffix) {
                $path = $base . $suffix;
                if (@file_exists($path) || @is_link($path)) {
                    $directories[] = $path;
                }
            }
        }
        // Public status remains available after setup. Do not expose absolute server paths then.
        $installed = @is_file($root . '/storage/installed.lock');
        $unwritable = [];
        foreach ($directories as $path) {
            // Looking up "." also requires directory traversal when hosts disable is_executable.
            $canTraverse = DIRECTORY_SEPARATOR !== '/' || (function_exists('is_executable')
                ? @is_executable($path)
                : @is_dir($path . '/.'));
            if (!@is_dir($path) || !@is_writable($path) || !$canTraverse) {
                $unwritable[] = $installed ? basename($path) : $path;
            }
        }

        $missingGd = self::missingGdFunction();
        $report = self::evaluate([
            'php' => PHP_VERSION,
            'pdo_mysql' => extension_loaded('pdo_mysql') && self::hasClass(\PDO::class),
            'json' => function_exists('json_encode') && function_exists('json_decode'),
            'mbstring' => extension_loaded('mbstring'),
            'zip' => self::hasClass(\ZipArchive::class),
            'curl' => self::hasCurl(),
            'streams' => (bool) ini_get('allow_url_fopen') && in_array('https', stream_get_wrappers(), true),
            'unwritable' => $unwritable,
            'gd' => $missingGd === null,
            'fileinfo' => self::hasClass(\finfo::class),
            'avif' => self::supportsImageFormat('avif'),
            'webp' => self::supportsImageFormat('webp'),
        ]);
        if ($missingGd !== null) {
            $report['details']['gd']['actual'] = 'Missing PHP function: ' . $missingGd;
        }

        return $report;
    }

    /**
     * @param array{php:string,pdo_mysql:bool,json:bool,mbstring:bool,zip:bool,curl:bool,streams:bool,unwritable:list<string>,gd:bool,fileinfo:bool,avif:bool,webp:bool} $env
     * @return array{ok:bool,phpVersion:string,checks:array<string,bool>,details:array<string,array<string,mixed>>}
     */
    public static function evaluate(array $env): array
    {
        $paths = $env['unwritable'];
        $transport = $env['curl'] ? 'cURL' : ($env['streams'] ? 'HTTPS streams' : 'No HTTPS transport');
        // id => label, result, Debian, RHEL, Alpine, hosting instructions, optional impact.
        $rules = [
            'php' => ['PHP 8.3+', version_compare($env['php'], self::MIN_PHP, '>='), 'php8.3', 'php', 'php83', 'Switch this site and its CLI to PHP 8.3 or newer.'],
            'pdo_mysql' => ['PDO MySQL', $env['pdo_mysql'], 'php8.3-mysql', 'php-mysqlnd', 'php83-pdo_mysql', 'Enable PDO and pdo_mysql (php.ini: extension=pdo_mysql).'],
            'json' => ['JSON', $env['json'], 'php8.3-common', 'php-common', 'php83', 'Use standard PHP 8.3 with built-in JSON. Allow json_encode and json_decode.'],
            'mbstring' => ['Multibyte strings', $env['mbstring'], 'php8.3-mbstring', 'php-mbstring', 'php83-mbstring', 'Enable mbstring (php.ini: extension=mbstring).'],
            'zip' => ['ZipArchive', $env['zip'], 'php8.3-zip', 'php-pecl-zip', 'php83-zip', 'Enable zip (php.ini: extension=zip) and ZipArchive.'],
            'http' => ['HTTPS downloads', $env['curl'] || $env['streams'], 'php8.3-curl', 'php-common', 'php83-curl', 'Enable cURL including curl_exec, or OpenSSL and allow_url_fopen=On in php.ini.'],
            'writable' => ['Writable directories', $paths === [], '', '', '', 'Check that the listed paths are directories. Grant PHP write and traversal rights and check open_basedir.'],
            'gd' => ['GD', $env['gd'], 'php8.3-gd', 'php-gd', 'php83-gd', 'Enable GD (php.ini: extension=gd) and remove the missing function from disable_functions.', 'Image resize, crop and optimization are disabled.'],
            'fileinfo' => ['Fileinfo', $env['fileinfo'], 'php8.3-common', 'php-common', 'php83-fileinfo', 'Enable fileinfo and the finfo class.', 'Media uploads are disabled because MIME types cannot be verified.'],
            'avif' => ['AVIF', $env['gd'] && $env['avif'], 'php8.3-gd', 'php-gd', 'php83-gd', 'Enable AVIF reading and writing in GD with libavif.', 'AVIF encoding is disabled.'],
            'webp' => ['WebP', $env['gd'] && $env['webp'], 'php8.3-gd', 'php-gd', 'php83-gd', 'Enable WebP reading and writing in GD with libwebp.', 'WebP encoding is disabled.'],
        ];
        $checks = $details = [];
        $actual = [
            'php' => $env['php'],
            'http' => $transport,
            'writable' => $paths === [] ? 'Writable' : 'Cannot write: ' . implode(', ', $paths),
        ];
        foreach ($rules as $id => $rule) {
            [$label, $ok, $deb, $rpm, $apk, $hosting] = $rule;
            $impact = $rule[6] ?? '';
            if ($impact === '') {
                $checks[$id] = $ok;
            }
            $permissions = 'chmod u+wx -- DIR (only if PHP owns DIR)';
            $details[$id] = [
                'id' => $id,
                'label' => $label,
                'ok' => $ok,
                'severity' => $impact === '' ? 'required' : 'optional',
                'actual' => $actual[$id] ?? ($ok ? 'Available' : 'Unavailable'),
                'impact' => $impact,
                'remediation' => [
                    'hosting' => $hosting,
                    'debian' => $deb === '' ? $permissions : 'sudo apt install ' . $deb,
                    'rhel' => $rpm === '' ? $permissions : 'sudo dnf install ' . $rpm,
                    'alpine' => $apk === '' ? $permissions : 'apk add ' . $apk,
                    'macos' => $id === 'writable' ? $permissions : 'brew install php@8.3',
                ],
                'docs' => 'https://github.com/lnked/hcms/blob/main/docs/installation.md#requirements',
            ];
        }
        $details['writable']['paths'] = $paths;

        return ['ok' => !in_array(false, $checks, true), 'phpVersion' => $env['php'], 'checks' => $checks, 'details' => $details];
    }
}
// END generated RequirementsChecker

$root = __DIR__;
$lock = $root . '/storage/installed.lock';
if (version_compare(PHP_VERSION, RequirementsChecker::MIN_PHP, '<')) {
    $current = PHP_VERSION;
    $report = RequirementsChecker::check($root);
    $commands = implode(PHP_EOL, $report['details']['php']['remediation']);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'HCMS requires PHP 8.3+, this CLI runs ' . $current . '.' . PHP_EOL . $commands . PHP_EOL);
        exit(1);
    }
    if (isset($_GET['action'])) {
        if ($_GET['action'] === 'status') {
            cms_install_send(200, cms_install_status($root, $report));
        }
        cms_install_block($report);
    }
    http_response_code(422);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"/>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"/>'
        . '<title>HCMS — PHP version</title><style>'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:system-ui,sans-serif;background:linear-gradient(160deg,#e8eef2 0%,#d5ebe6 45%,#e2e8f0 100%);'
        . 'color:#0f172a;padding:24px;box-sizing:border-box}'
        . '.box{max-width:420px;background:#fff;border:1px solid #cbd5e1;border-radius:16px;padding:28px 24px;'
        . 'box-shadow:0 12px 40px rgba(15,23,42,.08)}'
        . 'h1{font-size:28px;margin:0 0 4px;letter-spacing:-.02em}'
        . '.sub{color:#64748b;font-size:14px;margin:0 0 20px}'
        . 'p{margin:0 0 12px;line-height:1.5;font-size:15px}'
        . 'code{background:#f1f5f9;padding:2px 6px;border-radius:6px;font-size:13px}'
        . '.hint{color:#0d9488;font-size:13px;margin-top:16px}'
        . '</style></head><body><div class="box">'
        . '<h1>HCMS</h1><p class="sub">Installer</p>'
        . '<p><strong>HCMS requires PHP 8.3+</strong></p>'
        . '<p>This server is running <code>' . htmlspecialchars($current, ENT_QUOTES, 'UTF-8') . '</code>.</p>'
        . '<p class="hint">Update PHP in your hosting panel or switch the site to PHP 8.3+, then reload this page.</p>'
        . '<pre style="white-space:pre-wrap">' . htmlspecialchars($commands, ENT_QUOTES, 'UTF-8') . '</pre>'
        . '<a href="install.php">Check again</a></div></body></html>';
    exit(1);
}

const CMS_GITHUB_REPO = 'lnked/hcms';

// src/autoload.php resolves Cms\* without vendor/; only a pre-download tree
// (src/ not fetched yet) has to fall back to the Composer autoloader.
$autoload = is_file($root . '/src/autoload.php')
    ? $root . '/src/autoload.php'
    : $root . '/vendor/autoload.php';

// `php install.php` on a bare box: the wizard is web-only, so boot PHP's
// built-in server instead of dumping HTML into the terminal. The child process
// re-enters this file as the router, hence the cli-server branch below.
if (PHP_SAPI === 'cli') {
    $cliArgs = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];
    cms_install_cli_serve(array_map('strval', array_slice(array_values($cliArgs), 1)));
}

if (PHP_SAPI === 'cli-server') {
    $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $requestPath = is_string($requestPath) && !str_contains($requestPath, '..') ? $requestPath : '/';

    if ($requestPath !== '/install.php' && is_file($root . $requestPath)) {
        return false; // static file — the built-in server streams it itself
    }
    // Installed already: hand /admin and /api to the CMS front controller so the
    // link the wizard prints at the end actually resolves on this server.
    if ($requestPath !== '/install.php' && is_file($lock) && is_file($root . '/index.php')) {
        cms_install_cli_front($root . '/index.php');
    }
    cms_install_cli_authorize();
}

$action = $_GET['action'] ?? null;
/** @var array<string, mixed>|null $requestBody */
$requestBody = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && function_exists('json_decode')) {
    $decoded = json_decode((string) file_get_contents('php://input'), true);
    if (is_array($decoded)) {
        $requestBody = $decoded;
        if (isset($decoded['action']) && is_string($decoded['action'])) {
            $action = $decoded['action'];
        }
    }
}

$wantsJson = $action !== null
    || (isset($_SERVER['HTTP_ACCEPT']) && str_contains((string) $_SERVER['HTTP_ACCEPT'], 'application/json') && $_SERVER['REQUEST_METHOD'] === 'POST');

if (is_file($lock) && $wantsJson && $action !== 'status') {
    cms_install_send(403, ['error' => ['code' => 'INSTALLED', 'message' => 'CMS is already installed']]);
}

if ($wantsJson) {
    cms_install_api($root, $autoload, $lock, is_string($action) ? $action : 'status', $requestBody);
}

if (is_file($lock)) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><body><p>CMS already installed. <a href="/admin">Open Admin Panel</a></p></body></html>';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
echo cms_install_html();
exit;

/**
 * @param array<string, mixed> $payload
 *
 * @return never
 */
function cms_install_send(int $status, array $payload)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo function_exists('json_encode')
        ? json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        : cms_install_diagnostic_json($payload);
    exit;
}

/**
 * Only diagnostics and blocking errors can reach this fallback. The checker
 * rejects installation before any action if the JSON functions are disabled.
 *
 * @param mixed $value
 */
function cms_install_diagnostic_json($value): string
{
    if (is_array($value)) {
        $items = [];
        $list = array_values($value) === $value;
        foreach ($value as $key => $item) {
            $prefix = $list ? '' : cms_install_diagnostic_json((string) $key) . ':';
            $items[] = $prefix . cms_install_diagnostic_json($item);
        }
        $body = implode(',', $items);

        return $list ? '[' . $body . ']' : '{' . $body . '}';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (!is_string($value)) {
        return 'null';
    }
    if (!preg_match('//u', $value)) {
        $value = (string) preg_replace('/[\x80-\xff]/', '?', $value);
    }
    $escaped = preg_replace_callback('/[\x00-\x1f"\\\\]/', static function (array $match): string {
        return sprintf('\\u%04x', ord($match[0]));
    }, $value);

    return '"' . $escaped . '"';
}

/**
 * @param array<string, mixed>|null $requestBody
 *
 * @return never
 */
function cms_install_api(string $root, string $autoload, string $lock, string $action, ?array $requestBody = null)
{
    // File system warnings must not corrupt the JSON response on shared hosting.
    set_error_handler(static function (int $level, string $message): bool {
        if ((error_reporting() & $level) === 0) {
            return false;
        }

        throw new RuntimeException($message);
    }, E_WARNING);
    try {
        if ($action !== 'status') {
            $report = RequirementsChecker::check($root);
            if (!$report['ok']) {
                cms_install_block($report);
            }
        }
        $force = is_array($requestBody) && !empty($requestBody['force']);

        if (is_file($autoload)) {
            require $autoload;
            if (!class_exists(Cms\Core\Paths::class)) {
                cms_install_send(409, ['error' => [
                    'code' => 'BROKEN_INSTALL',
                    'message' => 'src/ is incomplete — run php scripts/restore.php diagnose',
                ]]);
            }
            $paths = new Cms\Core\Paths($root);
            $installer = new Cms\Install\Installer($paths);
            $downloader = new Cms\Install\ReleaseDownloader($paths);

            if ($action === 'status') {
                cms_install_send(200, $installer->status());
            }
            if ($action === 'latest') {
                cms_install_send(200, ['data' => $downloader->srcReady() ? ['skipped' => true] : $downloader->latestManifest()]);
            }
            if ($action === 'download') {
                cms_install_send(200, $downloader->download($force));
            }
            if ($action === 'test-connection') {
                $db = is_array($requestBody) && isset($requestBody['database']) && is_array($requestBody['database'])
                    ? $requestBody['database']
                    : [];
                $result = $installer->testConnection($db);
                cms_install_send($result['ok'] ? 200 : 400, $result);
            }
            if ($action === 'complete') {
                if (is_file($lock)) {
                    cms_install_send(403, ['error' => ['code' => 'INSTALLED', 'message' => 'CMS is already installed']]);
                }
                $adminUrl = $installer->complete(is_array($requestBody) ? $requestBody : []);
                cms_install_send(200, ['ok' => true, 'adminUrl' => $adminUrl]);
            }

            cms_install_send(400, ['error' => ['code' => 'BAD_REQUEST', 'message' => 'Unknown action']]);
        }

        if ($action === 'status') {
            cms_install_send(200, cms_install_status($root, RequirementsChecker::check($root)));
        }

        if ($action === 'download') {
            cms_install_inline_download($root, $force);
        }

        cms_install_send(409, [
            'error' => [
                'code' => 'FILES_MISSING',
                'message' => 'Download CMS files first or run composer install',
            ],
        ]);
    } catch (Cms\Install\ValidationException $e) {
        cms_install_send(422, [
            'error' => [
                'code' => 'VALIDATION_ERROR',
                'message' => $e->getMessage(),
                'fields' => $e->fields(),
            ],
        ]);
    } catch (Throwable $e) {
        cms_install_send(400, ['error' => ['code' => 'INSTALL_ERROR', 'message' => $e->getMessage()]]);
    }
}

/**
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function cms_install_status(string $root, array $report): array
{
    $name = basename($root);
    $inside = RequirementsChecker::isWebRoot($name);

    return [
        'installed' => is_file($root . '/storage/installed.lock'),
        'srcReady' => is_file($root . '/src/bootstrap.php'),
        'version' => is_file($root . '/VERSION') ? trim((string) @file_get_contents($root . '/VERSION')) : '0.0.0',
        'requirements' => $report,
        'installRootName' => $name,
        'insideWebRoot' => $inside,
        'suggestedPublicDir' => $inside ? $name : 'public',
    ];
}

/**
 * @param array<string, mixed> $report
 * @return never
 */
function cms_install_block(array $report)
{
    $failed = [];
    foreach ($report['details'] as $row) {
        if (!$row['ok'] && $row['severity'] === 'required') {
            $failed[] = $row['label'] . ': ' . $row['actual'] . '. ' . $row['remediation']['hosting'];
        }
    }
    cms_install_send(422, [
        'error' => ['code' => 'REQUIREMENTS_FAILED', 'message' => implode(' ', $failed)],
        'requirements' => $report,
    ]);
}

/** @return never */
function cms_install_inline_download(string $root, bool $force = false)
{
    if (!$force && is_file($root . '/src/bootstrap.php')) {
        cms_install_send(200, ['skipped' => true, 'reason' => 'src_present']);
    }

    $base = 'https://github.com/' . CMS_GITHUB_REPO . '/releases/latest/download/';
    $manifestRaw = cms_install_http($base . 'latest.json');
    $manifest = json_decode($manifestRaw, true);
    if (!is_array($manifest) || !isset($manifest['version']) || !is_string($manifest['version'])) {
        throw new RuntimeException('Invalid release manifest');
    }
    $version = $manifest['version'];
    $zipUrl = isset($manifest['zip']) && is_string($manifest['zip']) ? $manifest['zip'] : $base . 'cms-' . $version . '.zip';
    $expected = isset($manifest['sha256']) && is_string($manifest['sha256'])
        ? strtolower($manifest['sha256'])
        : strtolower(trim((string) preg_replace('/\s.*/', '', cms_install_http($base . 'cms-' . $version . '.zip.sha256'))));

    $storage = $root . '/storage';
    if (!is_dir($storage) && !mkdir($storage, 0775, true) && !is_dir($storage)) {
        throw new RuntimeException('Cannot create storage');
    }
    $tmp = $storage . '/cms-' . $version . '.zip';
    if (file_put_contents($tmp, cms_install_http($zipUrl)) === false) {
        throw new RuntimeException('Cannot write archive to ' . $tmp);
    }
    $actual = hash_file('sha256', $tmp);
    if ($actual === false || $expected === '' || !hash_equals($expected, $actual)) {
        @unlink($tmp);

        throw new RuntimeException('Release checksum mismatch');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);

        throw new RuntimeException('Unable to open archive');
    }
    if (!$zip->extractTo($root)) {
        throw new RuntimeException('Cannot extract archive to ' . $root);
    }
    $zip->close();
    @unlink($tmp);

    cms_install_send(200, [
        'skipped' => false,
        'version' => $version,
        'changelog' => $manifest['changelog'] ?? [],
    ]);
}

function cms_install_http(string $url): string
{
    $headers = ['User-Agent: hcms-installer'];
    $token = getenv('CMS_GITHUB_TOKEN') ?: getenv('GITHUB_TOKEN') ?: '';
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
        $headers[] = 'Accept: application/octet-stream';
    }

    if (RequirementsChecker::hasCurl()) {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl_init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!is_string($body) || $code >= 400) {
            throw new RuntimeException(
                'Download failed: ' . $url
                . ($code === 404
                    ? ' — repo private or release missing. Make lnked/hcms public, or set CMS_GITHUB_TOKEN.'
                    : ''),
            );
        }

        return $body;
    }

    $context = stream_context_create([
        'http' => [
            'timeout' => 60,
            'header' => implode("\r\n", $headers) . "\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if (!is_string($body)) {
        throw new RuntimeException('Download failed: ' . $url);
    }

    return $body;
}

function cms_install_html(): string
{
    return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1"/>
  <title>Install HCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700&family=Source+Sans+3:wght@400;500;600&display=swap" rel="stylesheet"/>
  <style>
    :root {
      --ink: #0f172a;
      --ink-soft: #334155;
      --muted: #64748b;
      --line: #cbd5e1;
      --panel: rgba(255, 255, 255, 0.92);
      --teal: #0d9488;
      --teal-deep: #0f766e;
      --ok: #15803d;
      --err: #b91c1c;
      --fair: #d97706;
      --good: #0d9488;
      --strong: #0f766e;
      --weak: #dc2626;
      --radius: 16px;
      --font-ui: "Source Sans 3", system-ui, sans-serif;
      --font-display: Outfit, system-ui, sans-serif;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: var(--font-ui);
      color: var(--ink);
      background:
        radial-gradient(900px 480px at 12% -10%, rgba(13, 148, 136, 0.22), transparent 55%),
        radial-gradient(700px 420px at 92% 8%, rgba(51, 65, 85, 0.14), transparent 50%),
        linear-gradient(165deg, #e8eef2 0%, #d9ebe7 42%, #e2e8f0 100%);
      padding: 40px 16px 64px;
    }
    .wrap { max-width: 560px; margin: 0 auto; }
    .brand {
      margin-bottom: 28px;
      animation: fadeUp 0.45s ease both;
    }
    .brand h1 {
      font-family: var(--font-display);
      font-size: clamp(2.4rem, 8vw, 3.25rem);
      font-weight: 700;
      letter-spacing: -0.04em;
      line-height: 1;
      margin: 0;
    }
    .brand p {
      margin: 8px 0 0;
      color: var(--muted);
      font-size: 1.05rem;
    }
    .rail {
      display: flex;
      gap: 6px;
      margin-bottom: 18px;
      animation: fadeUp 0.5s ease 0.05s both;
    }
    .rail-item {
      flex: 1;
      text-align: center;
      padding: 10px 4px;
      border-radius: 12px;
      background: rgba(255,255,255,0.45);
      border: 1px solid transparent;
      color: var(--muted);
      font-size: 12px;
      font-weight: 600;
      transition: border-color 0.2s, color 0.2s, background 0.2s, box-shadow 0.2s;
    }
    .rail-item .n {
      display: block;
      font-family: var(--font-display);
      font-size: 13px;
      margin-bottom: 2px;
    }
    .rail-item.done { color: var(--teal-deep); background: rgba(13,148,136,0.1); }
    .rail-item.active {
      color: var(--ink);
      background: var(--panel);
      border-color: rgba(13,148,136,0.35);
      box-shadow: 0 0 0 3px rgba(13,148,136,0.12);
      animation: pulseSoft 1.8s ease infinite;
    }
    .panel {
      background: var(--panel);
      border: 1px solid rgba(148,163,184,0.45);
      border-radius: var(--radius);
      padding: 22px 20px 20px;
      backdrop-filter: blur(10px);
      box-shadow: 0 18px 50px rgba(15,23,42,0.08);
      animation: fadeUp 0.55s ease 0.1s both;
    }
    .step { display: none; }
    .step.active { display: block; animation: fadeIn 0.28s ease; }
    h2 {
      font-family: var(--font-display);
      font-size: 1.2rem;
      font-weight: 600;
      margin: 0 0 14px;
      letter-spacing: -0.02em;
    }
    .checks { display: grid; gap: 8px; margin-bottom: 18px; }
    .check {
      display: flex;
      align-items: center;
      gap: 10px;
      font-size: 14px;
      color: var(--ink-soft);
    }
    .check .dot {
      width: 18px; height: 18px; border-radius: 50%;
      display: grid; place-items: center;
      font-size: 11px; font-weight: 700; color: #fff; flex-shrink: 0;
    }
    .check.ok .dot { background: var(--ok); }
    .check.fail .dot { background: var(--err); }
    .check.fail { color: var(--err); }
    .check.warn .dot { background: #946000; }
    .check.warn { color: #805100; }
    .check { align-items: flex-start; overflow-wrap: anywhere; }
    .check details { margin-top: 5px; color: var(--ink-soft); }
    .check summary { cursor: pointer; }
    .check code { display: block; margin: 5px 0; }
    .check a { color: inherit; }
    label {
      display: block;
      font-size: 13px;
      font-weight: 600;
      color: var(--ink-soft);
      margin: 12px 0 5px;
    }
    input {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid var(--line);
      border-radius: 10px;
      font: inherit;
      font-size: 15px;
      color: var(--ink);
      background: #fff;
      transition: border-color 0.15s, box-shadow 0.15s;
    }
    input:focus {
      outline: none;
      border-color: var(--teal);
      box-shadow: 0 0 0 3px rgba(13,148,136,0.18);
    }
    .lang-select {
      position: relative;
    }
    .lang-select select {
      width: 100%;
      appearance: none;
      -webkit-appearance: none;
      padding: 10px 44px 10px 12px;
      border: 1px solid var(--line);
      border-radius: 10px;
      font: inherit;
      font-size: 15px;
      font-weight: 500;
      color: var(--ink);
      background: #fff;
      cursor: pointer;
      transition: border-color 0.15s, box-shadow 0.15s;
    }
    .lang-select select:hover {
      border-color: #94a3b8;
    }
    .lang-select select:focus {
      outline: none;
      border-color: var(--teal);
      box-shadow: 0 0 0 3px rgba(13,148,136,0.18);
    }
    .lang-select::after {
      content: "";
      position: absolute;
      top: 50%;
      right: 14px;
      width: 10px;
      height: 10px;
      pointer-events: none;
      transform: translateY(-60%) rotate(45deg);
      border-right: 2px solid var(--muted);
      border-bottom: 2px solid var(--muted);
    }
    .lang-select:focus-within::after {
      border-color: var(--teal-deep);
    }
    input.invalid, select.invalid {
      border-color: var(--err);
    }
    input.invalid:focus, select.invalid:focus {
      border-color: var(--err);
      box-shadow: 0 0 0 3px rgba(185, 28, 28, 0.15);
    }
    .field-error {
      margin: 4px 0 0;
      font-size: 12px;
      font-weight: 600;
      color: var(--err);
    }
    .field-error:empty { display: none; }
    .row-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 18px; }
    button {
      font: inherit;
      font-weight: 600;
      font-size: 14px;
      border: 0;
      border-radius: 10px;
      padding: 11px 16px;
      cursor: pointer;
      background: var(--ink);
      color: #fff;
      transition: transform 0.12s, opacity 0.15s, background 0.15s;
    }
    button:hover:not(:disabled) { background: #1e293b; }
    button:active:not(:disabled) { transform: translateY(1px); }
    button:disabled { opacity: 0.55; cursor: not-allowed; }
    button.secondary {
      background: #fff;
      color: var(--ink);
      border: 1px solid var(--line);
    }
    button.secondary:hover:not(:disabled) { background: #f8fafc; }
    .input-with-actions {
      position: relative;
    }
    .input-with-actions input {
      padding-right: 76px;
    }
    .input-actions {
      position: absolute;
      top: 50%;
      right: 8px;
      transform: translateY(-50%);
      display: flex;
      align-items: center;
      gap: 2px;
    }
    button.icon-btn {
      display: grid;
      place-items: center;
      width: 28px;
      height: 28px;
      padding: 0;
      border: 0;
      border-radius: 8px;
      background: transparent;
      color: var(--muted);
      box-shadow: none;
    }
    button.icon-btn:hover:not(:disabled) {
      background: rgba(13, 148, 136, 0.1);
      color: var(--teal-deep);
    }
    button.icon-btn:active:not(:disabled) { transform: none; }
    button.icon-btn svg {
      width: 16px;
      height: 16px;
      display: block;
    }
    .progress-wrap {
      display: none;
      margin-top: 16px;
    }
    .progress-wrap.on { display: block; }
    .progress-track {
      height: 8px;
      border-radius: 999px;
      background: #e2e8f0;
      overflow: hidden;
    }
    .progress-fill {
      height: 100%;
      width: 0%;
      border-radius: inherit;
      background: linear-gradient(90deg, var(--teal), var(--teal-deep));
      transition: width 0.35s ease;
    }
    .progress-fill.indeterminate {
      width: 40% !important;
      animation: indeterminate 1.1s ease-in-out infinite;
    }
    .progress-label {
      margin: 8px 0 0;
      font-size: 13px;
      color: var(--muted);
    }
    .status { margin-top: 12px; font-size: 14px; min-height: 1.2em; }
    .status.ok { color: var(--ok); }
    .status.err { color: var(--err); }
    .status.muted { color: var(--muted); }
    .strength { margin-top: 8px; }
    .strength-track {
      height: 6px;
      border-radius: 999px;
      background: #e2e8f0;
      overflow: hidden;
    }
    .strength-fill {
      height: 100%;
      width: 0%;
      border-radius: inherit;
      transition: width 0.25s ease, background 0.25s ease;
    }
    .strength-fill.weak { width: 25%; background: var(--weak); }
    .strength-fill.fair { width: 50%; background: var(--fair); }
    .strength-fill.good { width: 75%; background: var(--good); }
    .strength-fill.strong { width: 100%; background: var(--strong); }
    .strength-label {
      margin: 6px 0 0;
      font-size: 12px;
      font-weight: 600;
      color: var(--muted);
    }
    .strength-label.weak { color: var(--weak); }
    .strength-label.fair { color: var(--fair); }
    .strength-label.good { color: var(--good); }
    .strength-label.strong { color: var(--strong); }
    .toast {
      position: fixed;
      bottom: 24px;
      left: 50%;
      transform: translateX(-50%) translateY(12px);
      background: var(--ink);
      color: #fff;
      padding: 10px 16px;
      border-radius: 10px;
      font-size: 13px;
      opacity: 0;
      pointer-events: none;
      transition: opacity 0.2s, transform 0.2s;
      z-index: 20;
    }
    .toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    .check-opt {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      margin: 16px 0 4px;
      font-size: 13px;
      font-weight: 500;
      color: var(--ink);
      cursor: pointer;
      line-height: 1.4;
    }
    .check-opt input {
      width: auto;
      margin: 2px 0 0;
      accent-color: var(--teal);
      flex-shrink: 0;
    }
    .hint-inline { color: var(--muted); font-weight: 400; }
    .done-panel { text-align: center; padding: 12px 0 4px; }
    .done-panel h2 { color: var(--ok); font-size: 1.45rem; }
    .done-panel a {
      display: inline-block;
      margin-top: 12px;
      color: #fff;
      background: var(--ink);
      text-decoration: none;
      padding: 11px 18px;
      border-radius: 10px;
      font-weight: 600;
    }
    @keyframes fadeUp {
      from { opacity: 0; transform: translateY(10px); }
      to { opacity: 1; transform: none; }
    }
    @keyframes fadeIn {
      from { opacity: 0; }
      to { opacity: 1; }
    }
    @keyframes pulseSoft {
      0%, 100% { box-shadow: 0 0 0 3px rgba(13,148,136,0.12); }
      50% { box-shadow: 0 0 0 5px rgba(13,148,136,0.18); }
    }
    @keyframes indeterminate {
      0% { transform: translateX(-120%); }
      100% { transform: translateX(280%); }
    }
    @media (max-width: 480px) {
      .rail-item .lbl { display: none; }
      .rail-item { padding: 10px 2px; }
      body { padding-top: 28px; }
    }
  </style>
</head>
<body>
  <div class="wrap">
    <header class="brand">
      <h1>HCMS</h1>
      <p>Install</p>
    </header>
    <nav class="rail" id="rail" aria-label="Install steps">
      <div class="rail-item active" data-step="0"><span class="n">1</span><span class="lbl">Files</span></div>
      <div class="rail-item" data-step="1"><span class="n">2</span><span class="lbl">Database</span></div>
      <div class="rail-item" data-step="2"><span class="n">3</span><span class="lbl">App</span></div>
      <div class="rail-item" data-step="3"><span class="n">4</span><span class="lbl">Admin</span></div>
    </nav>
    <div class="panel">
      <div id="s0" class="step active">
        <h2>System check</h2>
        <div id="req" class="checks" aria-live="polite"></div>
        <button type="button" id="btnCheck" class="secondary">Check again</button>
        <div class="row-actions">
          <button type="button" id="btnDownload" disabled>Download latest / continue</button>
          <button type="button" id="btnForceDl" disabled class="secondary" style="display:none">Re-download files</button>
        </div>
        <div id="dlProgress" class="progress-wrap">
          <div class="progress-track"><div id="dlFill" class="progress-fill"></div></div>
          <p id="dlLabel" class="progress-label"></p>
        </div>
        <p id="dlLog" class="status muted"></p>
        <div class="row-actions" id="dlRetryWrap" style="display:none">
          <button type="button" id="btnRetry" class="secondary">Retry download</button>
        </div>
      </div>
      <div id="s1" class="step">
        <h2>Database</h2>
        <label for="dbHost">Host</label><input id="dbHost" value="127.0.0.1"/>
        <p class="field-error" id="errDbHost"></p>
        <label for="dbPort">Port</label><input id="dbPort" value="3306"/>
        <p class="field-error" id="errDbPort"></p>
        <label for="dbName">Name</label><input id="dbName" value="hcms"/>
        <p class="field-error" id="errDbName"></p>
        <label for="dbUser">User</label><input id="dbUser" value="root"/>
        <p class="field-error" id="errDbUser"></p>
        <label for="dbPass">Password</label><input id="dbPass" type="password"/>
        <label for="dbCharset">Charset</label><input id="dbCharset" value="utf8mb4"/>
        <div class="row-actions">
          <button type="button" id="btnTest" class="secondary">Test connection</button>
          <button type="button" id="btnDb">Continue</button>
        </div>
        <p id="dbMsg" class="status"></p>
      </div>
      <div id="s2" class="step">
        <h2>Application</h2>
        <label for="appName">Name</label><input id="appName" value="HCMS"/>
        <p class="field-error" id="errAppName"></p>
        <label for="appUrl">URL</label><input id="appUrl"/>
        <p class="field-error" id="errAppUrl"></p>
        <label for="appTz">Timezone</label><input id="appTz" value="UTC"/>
        <p class="field-error" id="errAppTz"></p>
        <label for="appLang">Language</label>
        <div class="lang-select">
          <select id="appLang" aria-label="Language">
            <option value="en" selected>English</option>
            <option value="ru">Русский</option>
          </select>
        </div>
        <label for="appPublicDir">Web root folder</label>
        <input id="appPublicDir" list="publicDirList" value="public" placeholder="public"/>
        <p class="field-error" id="errAppPublicDir"></p>
        <datalist id="publicDirList">
          <option value="public"></option>
          <option value="public_html"></option>
          <option value="www"></option>
          <option value="htdocs"></option>
        </datalist>
        <p class="hint">Hosting document root must point to this folder. Admin URL = <code>/admin</code>.</p>
        <div class="row-actions">
          <button type="button" id="btnApp">Continue</button>
        </div>
      </div>
      <div id="s3" class="step">
        <h2>Administrator</h2>
        <label for="admName">Name</label><input id="admName"/>
        <p class="field-error" id="errAdmName"></p>
        <label for="admEmail">Email</label><input id="admEmail" type="email"/>
        <p class="field-error" id="errAdmEmail"></p>
        <label for="admPass">Password</label>
        <div class="input-with-actions">
          <input id="admPass" type="password" autocomplete="new-password"/>
          <div class="input-actions">
            <button type="button" id="btnGenPass" class="icon-btn" title="Generate" aria-label="Generate password">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
                <polyline points="21 3 21 9 15 9"/>
              </svg>
            </button>
            <button type="button" id="btnCopyPass" class="icon-btn" title="Copy" aria-label="Copy password">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="9" y="9" width="13" height="13" rx="2"/>
                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
              </svg>
            </button>
          </div>
        </div>
        <p class="field-error" id="errAdmPass"></p>
        <div class="strength" id="strengthBox" hidden>
          <div class="strength-track"><div id="strengthFill" class="strength-fill"></div></div>
          <p id="strengthLabel" class="strength-label"></p>
        </div>
        <label for="admPass2">Confirm</label><input id="admPass2" type="password" autocomplete="new-password"/>
        <p class="field-error" id="errAdmPass2"></p>
        <label class="check-opt" for="optTelemetry">
          <input type="checkbox" id="optTelemetry" checked/>
          <span>Share anonymous install stats <span class="hint-inline">(version, PHP, OS — no personal data)</span></span>
        </label>
        <div class="row-actions">
          <button type="button" id="btnInstall">Install</button>
        </div>
        <div id="instProgress" class="progress-wrap">
          <div class="progress-track"><div id="instFill" class="progress-fill"></div></div>
          <p id="instLabel" class="progress-label"></p>
        </div>
        <p id="instMsg" class="status"></p>
      </div>
      <div id="s4" class="step">
        <div class="done-panel">
          <h2>Installation completed</h2>
          <p class="status muted">CMS is ready.</p>
          <a id="openAdmin" href="/admin" onclick="try{sessionStorage.removeItem('hcms_token')}catch(e){}">Open Admin Panel</a>
        </div>
      </div>
    </div>
  </div>
  <div id="toast" class="toast" role="status">Copied</div>
  <script>
    const $ = (id) => document.getElementById(id);
    let wizardStep = 0;
    let reqOk = false;
    let progressTimer = null;

    function setWizardStep(n) {
      wizardStep = n;
      document.querySelectorAll('.step').forEach((el, i) => {
        el.classList.toggle('active', i === n);
      });
      document.querySelectorAll('.rail-item').forEach((el) => {
        const s = Number(el.dataset.step);
        el.classList.toggle('active', s === Math.min(n, 3));
        el.classList.toggle('done', s < n || n === 4);
        if (n === 4) el.classList.remove('active');
      });
    }

    function toast(msg) {
      const t = $('toast');
      t.textContent = msg;
      t.classList.add('show');
      setTimeout(() => t.classList.remove('show'), 1600);
    }

    function setProgress(wrapId, fillId, labelId, pct, label, indeterminate) {
      const wrap = $(wrapId);
      const fill = $(fillId);
      wrap.classList.add('on');
      fill.classList.toggle('indeterminate', !!indeterminate);
      if (!indeterminate) fill.style.width = Math.max(0, Math.min(100, pct)) + '%';
      $(labelId).textContent = label || '';
    }

    function resetProgress(wrapId, fillId, labelId) {
      clearInterval(progressTimer);
      progressTimer = null;
      const wrap = $(wrapId);
      const fill = $(fillId);
      wrap.classList.remove('on');
      fill.classList.remove('indeterminate');
      fill.style.width = '0%';
      $(labelId).textContent = '';
    }

    function runPhasedProgress(wrapId, fillId, labelId, phases) {
      let i = 0;
      clearInterval(progressTimer);
      const tick = () => {
        const p = phases[Math.min(i, phases.length - 1)];
        setProgress(wrapId, fillId, labelId, p.pct, p.label, !!p.indeterminate);
        if (i < phases.length - 1) i += 1;
      };
      tick();
      progressTimer = setInterval(tick, 900);
    }

    async function api(action, body = {}) {
      const res = await fetch('install.php?action=' + encodeURIComponent(action), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ action, ...body })
      });
      let data = {};
      try { data = await res.json(); } catch (_) {}
      if (!res.ok || data.error) {
        const msg = data.error?.message || data.error || 'Request failed';
        const err = new Error(typeof msg === 'string' ? msg : 'Request failed');
        err.code = data.error?.code || '';
        err.fields = data.error?.fields && typeof data.error.fields === 'object' ? data.error.fields : {};
        throw err;
      }
      return data;
    }

    const fieldErrorMap = {
      dbHost: 'errDbHost',
      dbPort: 'errDbPort',
      dbName: 'errDbName',
      dbUser: 'errDbUser',
      appName: 'errAppName',
      appUrl: 'errAppUrl',
      appTz: 'errAppTz',
      appPublicDir: 'errAppPublicDir',
      admName: 'errAdmName',
      admEmail: 'errAdmEmail',
      admPass: 'errAdmPass',
      admPass2: 'errAdmPass2'
    };
    const adminApiFields = {
      name: 'admName',
      email: 'admEmail',
      password: 'admPass',
      passwordConfirm: 'admPass2'
    };

    function firstFieldMessage(value) {
      if (Array.isArray(value)) return value[0] || '';
      return typeof value === 'string' ? value : '';
    }

    function clearFieldErrors(ids) {
      ids.forEach((id) => {
        const input = $(id);
        if (input) input.classList.remove('invalid');
        const errId = fieldErrorMap[id];
        if (errId && $(errId)) $(errId).textContent = '';
      });
    }

    function setFieldErrors(errors) {
      Object.entries(errors).forEach(([key, value]) => {
        const msg = firstFieldMessage(value);
        if (!msg) return;
        const inputId = adminApiFields[key] || key;
        const errId = fieldErrorMap[inputId];
        if ($(inputId)) $(inputId).classList.add('invalid');
        if (errId && $(errId)) $(errId).textContent = msg;
      });
    }

    function validateDatabase() {
      const ids = ['dbHost', 'dbPort', 'dbName', 'dbUser'];
      clearFieldErrors(ids);
      const errors = {};
      if (!$('dbHost').value.trim()) errors.dbHost = 'Host is required';
      const port = Number($('dbPort').value);
      if (!$('dbPort').value.trim() || !Number.isFinite(port) || port < 1 || port > 65535) {
        errors.dbPort = 'Enter a valid port (1–65535)';
      }
      if (!$('dbName').value.trim()) errors.dbName = 'Database name is required';
      if (!$('dbUser').value.trim()) errors.dbUser = 'User is required';
      setFieldErrors(errors);
      return Object.keys(errors).length === 0;
    }

    function validateApplication() {
      const ids = ['appName', 'appUrl', 'appTz', 'appPublicDir'];
      clearFieldErrors(ids);
      const errors = {};
      if (!$('appName').value.trim()) errors.appName = 'Name is required';
      const url = $('appUrl').value.trim();
      if (!url) {
        errors.appUrl = 'URL is required';
      } else {
        try {
          const parsed = new URL(url);
          if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            errors.appUrl = 'URL must start with http:// or https://';
          }
        } catch (_) {
          errors.appUrl = 'Enter a valid URL';
        }
      }
      if (!$('appTz').value.trim()) errors.appTz = 'Timezone is required';
      if (!$('appPublicDir').value.trim()) errors.appPublicDir = 'Web root folder is required';
      setFieldErrors(errors);
      return Object.keys(errors).length === 0;
    }

    function validateAdministrator() {
      const ids = ['admName', 'admEmail', 'admPass', 'admPass2'];
      clearFieldErrors(ids);
      const errors = {};
      const name = $('admName').value.trim();
      const email = $('admEmail').value.trim();
      const password = $('admPass').value;
      const confirm = $('admPass2').value;
      if (!name) errors.admName = 'Name is required';
      if (!email) {
        errors.admEmail = 'Email is required';
      } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        errors.admEmail = 'Enter a valid email';
      }
      if (!password) {
        errors.admPass = 'Password is required';
      } else if (password.length < 8) {
        errors.admPass = 'Password must be at least 8 characters';
      }
      if (!confirm) {
        errors.admPass2 = 'Please confirm the password';
      } else if (password !== confirm) {
        errors.admPass2 = 'Passwords do not match';
      }
      setFieldErrors(errors);
      return Object.keys(errors).length === 0;
    }

    function renderRequirements(report) {
      const platforms = { debian: 'Debian/Ubuntu', rhel: 'RHEL/Fedora', alpine: 'Alpine', macos: 'macOS' };
      $('req').replaceChildren();
      for (const row of Object.values(report.details)) {
        const item = document.createElement('div');
        item.className = 'check ' + (row.ok ? 'ok' : row.severity === 'optional' ? 'warn' : 'fail');
        const dot = document.createElement('span');
        dot.className = 'dot';
        dot.textContent = row.ok ? '✓' : '!';
        const text = document.createElement('div');
        text.textContent = row.label + ' (' + row.severity + ') — ' + row.actual;
        if (!row.ok) {
          const hint = document.createElement('div');
          hint.textContent = [row.impact, row.remediation.hosting].filter(Boolean).join(' ');
          const fixes = document.createElement('details');
          const summary = document.createElement('summary');
          summary.textContent = 'Server commands and documentation';
          fixes.append(summary);
          for (const [key, name] of Object.entries(platforms)) {
            const command = document.createElement('code');
            command.textContent = name + ': ' + row.remediation[key];
            fixes.append(command);
          }
          const link = document.createElement('a');
          link.href = row.docs;
          link.textContent = 'Installation guide';
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          fixes.append(link);
          text.append(hint, fixes);
        }
        item.append(dot, text);
        $('req').append(item);
      }
      reqOk = report.ok;
      $('btnDownload').disabled = $('btnForceDl').disabled = !reqOk;
    }

    function friendlyDownloadError(msg) {
      if (/latest\.json|404|release missing|private/i.test(msg)) {
        return 'Could not fetch the latest release. Publish a GitHub Release with latest.json, or check network access.';
      }
      return msg;
    }

    async function doDownload(force = false) {
      if (!reqOk) return;
      $('btnCheck').disabled = true;
      $('dlLog').textContent = '';
      $('dlLog').className = 'status muted';
      $('dlRetryWrap').style.display = 'none';
      $('btnDownload').disabled = true;
      $('btnForceDl').disabled = true;
      $('btnRetry').disabled = true;
      try {
        runPhasedProgress('dlProgress', 'dlFill', 'dlLabel', [
          { pct: 8, label: 'Checking…' },
          { pct: 18, label: 'Fetching release…' },
          { pct: 45, label: 'Downloading…', indeterminate: true },
          { pct: 78, label: 'Verifying…', indeterminate: true },
          { pct: 90, label: 'Extracting…', indeterminate: true }
        ]);
        if (!force) {
          const status = await api('status');
          if (!status.requirements.ok) {
            clearInterval(progressTimer);
            resetProgress('dlProgress', 'dlFill', 'dlLabel');
            renderRequirements(status.requirements);
            return;
          }
          if (status.srcReady) {
            clearInterval(progressTimer);
            setProgress('dlProgress', 'dlFill', 'dlLabel', 100, 'Files already present');
            $('dlLog').className = 'status ok';
            $('dlLog').textContent = 'Files already present — continue, or re-download to refresh.';
            $('btnForceDl').style.display = '';
            $('btnDownload').disabled = !reqOk;
            $('btnForceDl').disabled = !reqOk;
            setTimeout(() => setWizardStep(1), 350);
            return;
          }
        }
        try {
          await api('latest');
          setProgress('dlProgress', 'dlFill', 'dlLabel', 22, 'Fetching release…');
        } catch (_) { /* optional when vendor missing */ }
        const r = await api('download', { force: !!force });
        clearInterval(progressTimer);
        setProgress('dlProgress', 'dlFill', 'dlLabel', 100, 'Done');
        $('dlLog').className = 'status ok';
        $('dlLog').textContent = r.skipped ? 'Files already present' : ('Downloaded ' + r.version);
        $('btnForceDl').style.display = '';
        setTimeout(() => setWizardStep(1), 350);
      } catch (e) {
        clearInterval(progressTimer);
        resetProgress('dlProgress', 'dlFill', 'dlLabel');
        $('dlLog').className = 'status err';
        $('dlLog').textContent = friendlyDownloadError(e.message || 'Download failed');
        $('dlRetryWrap').style.display = 'flex';
        $('btnDownload').disabled = !reqOk;
        $('btnForceDl').disabled = !reqOk;
        $('btnRetry').disabled = false;
      } finally {
        $('btnCheck').disabled = false;
      }
    }

    function passwordStrength(pw) {
      if (!pw) return { level: '', label: '' };
      const len = pw.length;
      const lower = /[a-z]/.test(pw);
      const upper = /[A-Z]/.test(pw);
      const digit = /\d/.test(pw);
      const symbol = /[^A-Za-z0-9]/.test(pw);
      const classes = [lower, upper, digit, symbol].filter(Boolean).length;
      let score = classes;
      if (len >= 8) score += 1;
      if (len >= 12) score += 1;
      if (len >= 16) score += 1;
      if (/(.)\1{2,}/.test(pw)) score -= 1;
      if (/012|123|234|345|456|567|678|789|abc|bcd|cde/i.test(pw)) score -= 1;
      if (len < 8) return { level: 'weak', label: 'Weak' };
      if (score <= 3 || (len < 12 && classes < 3)) return { level: 'fair', label: 'Fair' };
      if (score <= 5 || classes < 4 || len < 16) return { level: 'good', label: 'Good' };
      return { level: 'strong', label: 'Strong' };
    }

    function updateStrength() {
      const pw = $('admPass').value;
      const box = $('strengthBox');
      const fill = $('strengthFill');
      const label = $('strengthLabel');
      if (!pw) {
        box.hidden = true;
        return;
      }
      const s = passwordStrength(pw);
      box.hidden = false;
      fill.className = 'strength-fill ' + s.level;
      label.className = 'strength-label ' + s.level;
      label.textContent = s.label;
    }

    function generatePassword() {
      const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*-_=+';
      const bytes = new Uint8Array(20);
      crypto.getRandomValues(bytes);
      let out = '';
      for (let i = 0; i < bytes.length; i++) out += alphabet[bytes[i] % alphabet.length];
      $('admPass').type = 'text';
      $('admPass2').type = 'text';
      $('admPass').value = out;
      $('admPass2').value = out;
      clearFieldErrors(['admPass', 'admPass2']);
      updateStrength();
    }

    async function copyPassword() {
      const pw = $('admPass').value;
      if (!pw) return;
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(pw);
        } else {
          const ta = document.createElement('textarea');
          ta.value = pw;
          document.body.appendChild(ta);
          ta.select();
          document.execCommand('copy');
          ta.remove();
        }
        toast('Copied');
      } catch (_) {
        toast('Copy failed');
      }
    }

    $('appUrl').value = location.origin;

    async function checkAgain() {
      reqOk = false;
      $('btnDownload').disabled = $('btnForceDl').disabled = $('btnCheck').disabled = true;
      $('dlRetryWrap').style.display = 'none';
      $('dlLog').textContent = '';
      try {
        const s = await api('status');
        if (s.installed) { location.href = '/admin'; return; }
        renderRequirements(s.requirements);
        if (s.suggestedPublicDir) $('appPublicDir').value = s.suggestedPublicDir;
        $('btnForceDl').style.display = s.srcReady ? '' : 'none';
        $('btnDownload').textContent = s.srcReady ? 'Continue' : 'Download latest / continue';
        if (s.srcReady && reqOk) {
          $('dlLog').className = 'status ok';
          $('dlLog').textContent = 'Files already present — continue, or re-download to refresh.';
        }
      } catch (e) {
        $('req').textContent = e.message;
      } finally {
        $('btnCheck').disabled = false;
      }
    }

    $('btnCheck').onclick = checkAgain;
    checkAgain();

    $('btnDownload').onclick = () => doDownload(false);
    $('btnForceDl').onclick = () => doDownload(true);
    $('btnRetry').onclick = () => doDownload(true);

    const db = () => ({
      host: $('dbHost').value, port: Number($('dbPort').value), name: $('dbName').value,
      user: $('dbUser').value, password: $('dbPass').value, charset: $('dbCharset').value
    });

    $('btnTest').onclick = async () => {
      if (!validateDatabase()) return;
      try {
        const r = await api('test-connection', { database: db() });
        $('dbMsg').className = r.ok ? 'status ok' : 'status err';
        $('dbMsg').textContent = r.ok ? 'Connection successful' : (r.error || 'Failed');
      } catch (e) {
        $('dbMsg').className = 'status err';
        $('dbMsg').textContent = e.message;
      }
    };
    $('btnDb').onclick = async () => {
      if (!validateDatabase()) return;
      $('btnDb').disabled = true;
      try {
        await api('test-connection', { database: db() });
        setWizardStep(2);
      } catch (e) {
        $('dbMsg').className = 'status err';
        $('dbMsg').textContent = e.message;
      } finally {
        $('btnDb').disabled = false;
      }
    };
    $('btnApp').onclick = () => {
      if (!validateApplication()) return;
      setWizardStep(3);
    };

    $('btnGenPass').onclick = () => generatePassword();
    $('btnCopyPass').onclick = () => copyPassword();
    $('admPass').addEventListener('input', updateStrength);
    ['admName', 'admEmail', 'admPass', 'admPass2'].forEach((id) => {
      $(id).addEventListener('input', () => clearFieldErrors([id]));
    });
    ['dbHost', 'dbPort', 'dbName', 'dbUser'].forEach((id) => {
      $(id).addEventListener('input', () => clearFieldErrors([id]));
    });
    ['appName', 'appUrl', 'appTz', 'appPublicDir'].forEach((id) => {
      $(id).addEventListener('input', () => clearFieldErrors([id]));
    });

    $('btnInstall').onclick = async () => {
      $('instMsg').textContent = '';
      $('instMsg').className = 'status';
      if (!validateAdministrator()) return;
      $('btnInstall').disabled = true;
      try {
        runPhasedProgress('instProgress', 'instFill', 'instLabel', [
          { pct: 15, label: 'Validating…' },
          { pct: 40, label: 'Writing config…' },
          { pct: 70, label: 'Migrating…', indeterminate: true },
          { pct: 90, label: 'Creating admin…', indeterminate: true }
        ]);
        const installed = await api('complete', {
          database: db(),
          application: {
            name: $('appName').value,
            url: $('appUrl').value,
            timezone: $('appTz').value,
            language: $('appLang').value,
            publicDir: $('appPublicDir').value || 'public'
          },
          administrator: {
            name: $('admName').value,
            email: $('admEmail').value,
            password: $('admPass').value,
            passwordConfirm: $('admPass2').value
          },
          telemetry: !!$('optTelemetry').checked,
          telemetrySource: 'wizard'
        });
        if (installed && installed.adminUrl) {
          const link = $('openAdmin');
          if (link) link.setAttribute('href', installed.adminUrl);
        }
        try { sessionStorage.removeItem('hcms_token'); } catch (e) {}
        clearInterval(progressTimer);
        setProgress('instProgress', 'instFill', 'instLabel', 100, 'Done');
        setWizardStep(4);
      } catch (e) {
        clearInterval(progressTimer);
        resetProgress('instProgress', 'instFill', 'instLabel');
        if (e.fields && Object.keys(e.fields).length) {
          setFieldErrors(e.fields);
          $('instMsg').className = 'status';
          $('instMsg').textContent = '';
        } else {
          $('instMsg').className = 'status err';
          $('instMsg').textContent = e.message;
        }
        $('btnInstall').disabled = false;
      }
    };
  </script>
</body>
</html>
HTML;
}

/**
 * Serve the wizard over PHP's built-in server.
 *
 * A fresh box has the file but no vhost, and the installer is a web UI — so the
 * CLI entrypoint is a supervisor: it picks a free port, mints a one-time key and
 * re-execs itself as the router. The key matters because the default bind is
 * 0.0.0.0: a wizard that creates the admin account must not be open to whoever
 * scans the port first.
 *
 * @param list<string> $args
 *
 * @return never
 */
function cms_install_cli_serve(array $args)
{
    $host = '0.0.0.0';
    $port = 8080;

    foreach ($args as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            fwrite(STDOUT, 'Usage: php install.php [--host=0.0.0.0] [--port=8080]' . PHP_EOL);
            exit(0);
        }
        if (str_starts_with($arg, '--host=')) {
            $host = trim(substr($arg, 7));
        } elseif (str_starts_with($arg, '--port=')) {
            $port = (int) substr($arg, 7);
        }
    }

    if ($host === '') {
        $host = '0.0.0.0';
    }
    if ($port < 1 || $port > 65535) {
        $port = 8080;
    }
    $port = cms_install_cli_port($host, $port);
    $key = bin2hex(random_bytes(16));

    $command = escapeshellarg(PHP_BINARY)
        . ' -S ' . escapeshellarg($host . ':' . $port)
        . ' -t ' . escapeshellarg(__DIR__)
        . ' ' . escapeshellarg(__FILE__);

    if (!function_exists('passthru')) {
        fwrite(STDERR, 'passthru() is disabled — start the wizard manually:' . PHP_EOL . '  ' . $command . PHP_EOL);
        exit(1);
    }

    fwrite(STDOUT, PHP_EOL . 'HCMS installer — PHP ' . PHP_VERSION . PHP_EOL . PHP_EOL);
    foreach (cms_install_cli_urls($host, $port, $key) as $url) {
        fwrite(STDOUT, '  ' . $url . PHP_EOL);
    }
    fwrite(STDOUT, PHP_EOL . 'The key in the URL is what keeps the wizard private. Ctrl+C to stop.' . PHP_EOL . PHP_EOL);

    putenv('CMS_INSTALL_KEY=' . $key);
    if (DIRECTORY_SEPARATOR === '/') {
        // The wizard downloads a zip while the browser polls status: a single
        // blocking worker would deadlock the UI on itself.
        putenv('PHP_CLI_SERVER_WORKERS=4');
    }

    $status = 0;
    passthru($command, $status);
    exit($status);
}

/**
 * First port that actually binds, so a busy 8080 does not abort the install.
 */
function cms_install_cli_port(string $host, int $port): int
{
    $bind = $host === '0.0.0.0' ? '0.0.0.0' : $host;

    for ($candidate = $port; $candidate <= $port + 20 && $candidate < 65536; $candidate++) {
        $socket = @stream_socket_server('tcp://' . $bind . ':' . $candidate, $errno, $errstr);
        if ($socket !== false) {
            fclose($socket);

            return $candidate;
        }
    }

    return $port;
}

/**
 * @return list<string>
 */
function cms_install_cli_urls(string $host, int $port, string $key): array
{
    $suffix = '/install.php?key=' . $key;
    if ($host !== '0.0.0.0') {
        return ['http://' . $host . ':' . $port . $suffix];
    }

    $urls = ['http://127.0.0.1:' . $port . $suffix];
    $routable = cms_install_cli_routable_ip();
    if ($routable !== '') {
        $urls[] = 'http://' . $routable . ':' . $port . $suffix;
    }

    return $urls;
}

/**
 * Address of the default-route interface — the one an SSH user can reach. UDP
 * "connect" only fills the socket's local end, nothing is sent.
 */
function cms_install_cli_routable_ip(): string
{
    $socket = @stream_socket_client('udp://8.8.8.8:53', $errno, $errstr, 1);
    if ($socket === false) {
        return '';
    }
    $name = (string) @stream_socket_get_name($socket, false);
    fclose($socket);

    $separator = strrpos($name, ':');
    $ip = $separator === false ? '' : substr($name, 0, $separator);

    return $ip === '0.0.0.0' || $ip === '127.0.0.1' ? '' : $ip;
}

/**
 * Gate every cli-server request on the key printed at boot. The first hit
 * exchanges it for a cookie so the wizard's fetch() calls stay authorized.
 */
function cms_install_cli_authorize(): void
{
    $expected = (string) getenv('CMS_INSTALL_KEY');
    if ($expected === '') {
        return;
    }

    $supplied = isset($_GET['key']) ? (string) $_GET['key'] : '';
    if ($supplied !== '' && hash_equals($expected, $supplied)) {
        setcookie('cms_install_key', $expected, ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);

        return;
    }

    $cookie = isset($_COOKIE['cms_install_key']) ? (string) $_COOKIE['cms_install_key'] : '';
    if ($cookie !== '' && hash_equals($expected, $cookie)) {
        return;
    }

    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden — open the URL with the key printed by `php install.php`.' . PHP_EOL;
    exit;
}

/**
 * Own scope: the front controller must not inherit the router's variables.
 *
 * @return never
 */
function cms_install_cli_front(string $front)
{
    require $front;
    exit;
}
