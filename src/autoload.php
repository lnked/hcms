<?php

declare(strict_types=1);

/**
 * Class loading that survives a broken vendor/.
 *
 * The CMS has no runtime Composer dependencies — vendor/ only ever holds the
 * generated autoloader — so a mis-generated or half-written vendor tree must
 * not be able to take the site down. This built-in PSR-4 loader is prepended
 * and resolves Cms\* straight from src/; vendor/autoload.php is still loaded
 * afterwards when present, for dev tools and any future package.
 */

require __DIR__ . '/register-loader.php';

if (is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
    require dirname(__DIR__) . '/vendor/autoload.php';
}
