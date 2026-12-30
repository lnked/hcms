<?php

declare(strict_types=1);

namespace Cms\Core;

// Keep this class self-contained and parseable before loading src/ on older PHP.
// Run php scripts/sync-installer.php after changes.
final class RequirementsChecker
{
    public const MIN_PHP = '8.3.0';

    public static function isWebRoot(string $name): bool
    {
        return \in_array($name, ['public', 'public_html', 'www', 'htdocs'], true);
    }

    public static function hasCurl(): bool
    {
        return \function_exists('curl_init') && \function_exists('curl_setopt_array')
            && \function_exists('curl_exec') && \function_exists('curl_getinfo');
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
            if (!\function_exists($function)) {
                return $function;
            }
        }

        return null;
    }

    /** Storage formats must also be readable when generating new variants. */
    public static function supportsImageFormat(string $format): bool
    {
        return self::missingGdFunction() === null
            && \function_exists('image' . $format)
            && \function_exists('imagecreatefrom' . $format);
    }

    public static function hasClass(string $class): bool
    {
        // PHP 8.3 can leave a disabled internal class registered without usable methods.
        $disabled = array_map('trim', explode(',', strtolower((string) \ini_get('disable_classes'))));

        return class_exists($class, false) && !\in_array(strtolower($class), $disabled, true);
    }

    /** @return array<string, mixed> */
    public static function check(string $root, ?string $projectRoot = null): array
    {
        $directories = [$root];
        // Status can only infer the destination. The layout step knows the
        // actual project root, including custom document-root names.
        if ($projectRoot !== null || self::isWebRoot(basename($root))) {
            $directories[] = $projectRoot ?? \dirname($root);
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
            $canTraverse = DIRECTORY_SEPARATOR !== '/' || (\function_exists('is_executable')
                ? @is_executable($path)
                : @is_dir($path . '/.'));
            if (!@is_dir($path) || !@is_writable($path) || !$canTraverse) {
                $unwritable[] = $installed ? basename($path) : $path;
            }
        }

        $missingGd = self::missingGdFunction();
        $report = self::evaluate([
            'php' => PHP_VERSION,
            'pdo_mysql' => \extension_loaded('pdo_mysql') && self::hasClass(\PDO::class),
            'json' => \function_exists('json_encode') && \function_exists('json_decode'),
            'mbstring' => \extension_loaded('mbstring'),
            'zip' => self::hasClass(\ZipArchive::class),
            'curl' => self::hasCurl(),
            'streams' => (bool) \ini_get('allow_url_fopen') && \in_array('https', stream_get_wrappers(), true),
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

        return ['ok' => !\in_array(false, $checks, true), 'phpVersion' => $env['php'], 'checks' => $checks, 'details' => $details];
    }
}
