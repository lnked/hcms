<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Core\Paths;
use Cms\Core\RequirementsChecker;
use Cms\Install\Installer;
use PHPUnit\Framework\TestCase;

final class RequirementsCheckerTest extends TestCase
{
    private const VPS = [
        'php' => '8.3.0', 'pdo_mysql' => true, 'json' => true, 'mbstring' => true,
        'zip' => true, 'curl' => true, 'streams' => false, 'unwritable' => [],
        'gd' => true, 'fileinfo' => true, 'avif' => true, 'webp' => true,
    ];

    public function testSharedHostingCanUseStreamsWithoutMediaExtensions(): void
    {
        $result = RequirementsChecker::evaluate([
            'curl' => false, 'streams' => true, 'gd' => false, 'fileinfo' => false,
        ] + self::VPS);
        self::assertTrue($result['ok']);
        self::assertSame('HTTPS streams', $result['details']['http']['actual']);
        foreach (['gd', 'fileinfo', 'webp', 'avif'] as $id) {
            self::assertFalse($result['details'][$id]['ok']);
            self::assertSame('optional', $result['details'][$id]['severity']);
            self::assertNotEmpty($result['details'][$id]['impact']);
        }
    }

    public function testEachRequiredFailureBlocksUntilFixed(): void
    {
        foreach (['php' => '8.2.9', 'pdo_mysql' => false, 'json' => false, 'mbstring' => false,
            'zip' => false, 'curl' => false, 'unwritable' => ['/srv/site', '/srv/site/public_html/storage']] as $key => $value) {
            $id = ['curl' => 'http', 'unwritable' => 'writable'][$key] ?? $key;
            $result = RequirementsChecker::evaluate([$key => $value] + self::VPS);
            self::assertFalse($result['ok'], $id);
            self::assertFalse($result['checks'][$id]);
            $row = $result['details'][$id];
            self::assertSame($id, $row['id']);
            self::assertSame('required', $row['severity']);
            self::assertNotEmpty($row['docs']);
            foreach (['debian', 'rhel', 'alpine', 'macos', 'hosting'] as $platform) {
                self::assertNotEmpty($row['remediation'][$platform]);
            }
            if ($id === 'writable') {
                self::assertSame($value, $row['paths']);
            }
        }
        self::assertTrue(RequirementsChecker::evaluate(self::VPS)['ok']);
    }

    public function testStatusAndStandaloneUseIdenticalRules(): void
    {
        $root = \dirname(__DIR__);
        self::assertSame(RequirementsChecker::check($root), (new Installer(new Paths($root)))->status()['requirements']);
        $expected = require $root . '/scripts/sync-installer.php';
        self::assertSame($expected, file_get_contents($root . '/install.php'));
    }
}
