<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
$path = $root . '/install.php';
$installer = (string) file_get_contents($path);
$checker = strstr((string) file_get_contents($root . '/src/Core/RequirementsChecker.php'), 'final class RequirementsChecker');
$start = strpos($installer, '// BEGIN generated RequirementsChecker');
$end = strpos($installer, '// END generated RequirementsChecker');
if ($checker === false || $start === false || $end === false || $start >= $end) {
    throw new RuntimeException('Missing installer markers or checker class');
}

// The global standalone script needs unqualified native calls (PHP CS Fixer).
$checker = preg_replace('/\\\\([a-z_]+)\\(/', '$1(', $checker);
$block = "// BEGIN generated RequirementsChecker — php scripts/sync-installer.php\n" . $checker;
$generated = substr_replace($installer, $block, $start, $end - $start);
if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return $generated;
}
if (file_put_contents($path, $generated) === false) {
    throw new RuntimeException('Cannot update install.php');
}
