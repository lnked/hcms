<?php

declare(strict_types=1);

$cmsRoot = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($cmsRoot): void {
    if (!str_starts_with($class, 'Cms\\')) {
        return;
    }
    $file = $cmsRoot . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);
