<?php

declare(strict_types=1);

namespace Cms\Tests;

use PHPUnit\Framework\TestCase;

final class SeedDemoCliTest extends TestCase
{
    public function testHelpExplainsEntryDelayAndDefaultRateLimits(): void
    {
        $script = \dirname(__DIR__) . '/scripts/seed-demo.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --help', $lines, $status);
        self::assertSame(0, $status);
        $help = implode("\n", $lines);
        self::assertMatchesRegularExpression('/--delay-ms=N.*default: 600 ms/', $help);
        self::assertStringContainsString('120 req/min per IP', $help);
        self::assertStringContainsString('300 req/min per admin token', $help);
    }
}
