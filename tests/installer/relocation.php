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
