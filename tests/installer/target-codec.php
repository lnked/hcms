<?php

declare(strict_types=1);

use Cms\Core\Paths;
use Cms\Database\Connection;
use Cms\Media\MediaService;

// Exercise a real multipart upload in the disposable smoke-test document root.
if (PHP_SAPI === 'cli') {
    $png = file_get_contents($argv[1]);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: multipart/form-data; boundary=fixture',
        'content' => "--fixture\r\nContent-Disposition: form-data; name=\"file\"; filename=\"source.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n" . $png . "\r\n--fixture--\r\n",
    ]]);
    $response = file_get_contents('http://127.0.0.1:18734/target-codec.php', false, $context);
    if ($response !== 'OK') {
        throw new RuntimeException('Target codec test failed: ' . $response);
    }
    echo "unreadable target refused OK\n";
    exit;
}
if (PHP_SAPI !== 'cli-server' || !is_file(__DIR__ . '/.installer-fixture')) {
    exit;
}

require __DIR__ . '/src/autoload.php';
$db = new Connection(new PDO('sqlite::memory:'));
$db->execRaw('CREATE TABLE cms_media (
    id INTEGER PRIMARY KEY, parent_id INTEGER, source_id INTEGER, uploaded_by INTEGER,
    mime TEXT, disk_path TEXT, variant_key TEXT, original_name TEXT, size INTEGER,
    width INTEGER, height INTEGER, created_at TEXT
)');
$db->execRaw('CREATE TABLE cms_media_refs (media_id INTEGER, resource_id INTEGER)');
$paths = new Paths(__DIR__);
$media = new MediaService($db, $paths);
$sizes = [['prefix' => 'small', 'position' => 'center', 'mode' => 'resize', 'width' => 4, 'height' => 4]];
$original = file_get_contents($_FILES['file']['tmp_name']);
foreach (['jpeg', 'webp', 'avif'] as $format) {
    if (MediaService::encodeCapabilities()[$format]) {
        throw new RuntimeException('Missing decoder advertised for ' . $format);
    }
    $upload = $media->uploadWithTransforms($_FILES['file'], $sizes, encodeFormat: $format);
    if (!$upload['warning'] || $upload['variants'] !== [] || $upload['media']['mime'] !== 'image/png') {
        throw new RuntimeException('Upload did not preserve PNG for ' . $format);
    }
    $id = $upload['id'];
    $before = $db->select('SELECT * FROM cms_media ORDER BY id');
    $path = $paths->media() . '/' . $db->selectOne('SELECT disk_path FROM cms_media WHERE id = :id', ['id' => $id])['disk_path'];
    foreach ([
        fn () => $media->optimize($id, ['quality' => 80, 'format' => $format]),
        fn () => $media->applyEdit($id, ['rotation' => 90], $sizes, encodeFormat: $format),
        fn () => $media->regenerateVariants($id, [], encodeFormat: $format),
    ] as $operation) {
        try {
            $operation();

            throw new RuntimeException('Accepted unreadable format ' . $format);
        } catch (InvalidArgumentException $e) {
            if (!str_contains($e->getMessage(), $format) || file_get_contents($path) !== $original
                || $before !== $db->select('SELECT * FROM cms_media ORDER BY id')) {
                throw new RuntimeException('Unexpected changes after refusal', 0, $e);
            }
        }
    }
}
echo 'OK';
