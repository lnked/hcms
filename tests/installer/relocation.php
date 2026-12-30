<?php

declare(strict_types=1);

use Cms\Auth\Password;
use Cms\Core\Paths;
use Cms\Core\Version;
use Cms\Database\PendingMigrations;
use Cms\Install\Installer;
use Cms\Install\InstallTelemetry;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !is_file($argv[1] . '/.installer-fixture')) {
    exit(1);
}
$root = realpath($argv[1]);
require $root . '/src/autoload.php';
// A custom docroot only becomes known when the user chooses its name.
$parent = dirname($root) . '/custom-layout';
$web = $parent . '/my_site';
mkdir($web . '/public', 0775, true);
mkdir($web . '/src');
file_put_contents($web . '/public/index.php', 'front');
file_put_contents($web . '/src/bootstrap.php', 'source');
$custom = new Installer(new Paths($web));
$blockedPaths = [$parent];
foreach (['cache', 'logs', 'uploads'] as $name) {
    foreach ([$web, $parent] as $base) {
        $directory = $base . '/storage/' . $name;
        mkdir($directory, 0775, true);
        file_put_contents($directory . '/.gitkeep', $base);
        $blockedPaths[] = $directory;
    }
}
foreach ($blockedPaths as $blocked) {
    chmod($blocked, 0555);
    clearstatcache();
    try {
        $custom->preparePublicLayout('my_site');

        throw new LogicException('Unexpected relocation with read-only ' . $blocked);
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), $blocked) || is_file($web . '/index.php')
            || is_file($parent . '/src/bootstrap.php') || !is_file($web . '/public/index.php')
            || !is_file($web . '/src/bootstrap.php')) {
            throw new RuntimeException('Layout changed before rejecting ' . $blocked, 0, $e);
        }
    } finally {
        chmod($blocked, 0755);
        clearstatcache();
    }
}
if ($custom->preparePublicLayout('my_site')->root !== $parent || !is_file($parent . '/src/bootstrap.php')) {
    throw new RuntimeException('Custom layout did not recover after restoring access');
}
echo "custom docroot and storage preflight OK\n";

mkdir($root . '/vendor');
file_put_contents($root . '/vendor/autoload.php', '<?php throw new RuntimeException("Composer loaded twice");');
$installer = new Installer(new Paths($root));
$paths = $installer->preparePublicLayout('public_html');
foreach ([PendingMigrations::class, Password::class, Version::class, InstallTelemetry::class] as $class) {
    if (!class_exists($class) || !str_starts_with((string) (new ReflectionClass($class))->getFileName(), $paths->root . '/src/')) {
        throw new RuntimeException('Failed to load relocated ' . $class);
    }
}
echo "relocated loader OK\n";
