<?php

declare(strict_types=1);

use Cms\Core\Paths;
use Cms\Core\RequirementsChecker;
use Cms\Database\Connection;
use Cms\Media\MediaService;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !is_file($argv[1] . '/.installer-fixture')) {
    exit(1);
}
$root = realpath($argv[1]);
require $root . '/src/autoload.php';
$db = new Connection(new PDO('sqlite::memory:'));
$db->execRaw('CREATE TABLE cms_media (id INTEGER, parent_id INTEGER, source_id INTEGER, uploaded_by INTEGER, mime TEXT, disk_path TEXT)');
$db->execRaw('CREATE TABLE cms_media_refs (media_id INTEGER, resource_id INTEGER)');
$db->execRaw("INSERT INTO cms_media VALUES (1,NULL,NULL,NULL,'image/png','cover.png'),(2,1,NULL,NULL,'image/png','small.png')");
$format = $argv[2] ?? 'png';
$db->execute('UPDATE cms_media SET mime = :mime WHERE id = 1', ['mime' => 'image/' . $format]);
if (!is_dir($root . '/storage/uploads')) {
    mkdir($root . '/storage/uploads');
}
$variant = $root . '/storage/uploads/small.png';
file_put_contents($variant, 'existing');
$fixture = $root . '/fixture.' . $format;
file_put_contents($root . '/storage/uploads/cover.png', is_file($fixture) ? file_get_contents($fixture) : 'original');
$media = new MediaService($db, new Paths($root));
try {
    $media->regenerateVariants(1, [['prefix' => 'small', 'position' => 'center', 'mode' => 'resize', 'width' => 10, 'height' => 10]]);

    throw new RuntimeException('Regeneration accepted without GD');
} catch (InvalidArgumentException $e) {
    if (!str_contains(strtolower($e->getMessage()), 'gd') || !$db->selectOne('SELECT id FROM cms_media WHERE id = 2')
        || !is_file($variant) || file_get_contents($variant) !== 'existing') {
        throw new RuntimeException('Lost existing variant on GD failure', 0, $e);
    }
}
$details = RequirementsChecker::check($root)['details'];
$capabilities = MediaService::encodeCapabilities();
if (isset($argv[3]) && ($details['gd']['ok'] || in_array(true, $capabilities, true))) {
    throw new RuntimeException('Unavailable transforms advertised despite disabled ' . $argv[3]);
}
if (($capabilities[$format] ?? false) || $details['avif']['ok'] !== $capabilities['avif']
    || $details['webp']['ok'] !== $capabilities['webp']) {
    throw new RuntimeException('Installer and API must agree on usable codecs');
}
echo 'variant preserved and capabilities verified (' . ini_get('disable_functions') . ") OK\n";
