<?php

declare(strict_types=1);

namespace Cms\Tests;

use PHPUnit\Framework\TestCase;

final class SeedDemoRelationsTest extends TestCase
{
    public function testDemoRelationsOnlyPointToPreviouslySeededResources(): void
    {
        $script = file_get_contents(\dirname(__DIR__) . '/scripts/seed-demo.php');
        self::assertIsString($script);
        $seeded = [];
        $targets = [];
        foreach (explode('], $delayMs);', $script) as $step) {
            preg_match_all("/'relatedSlug' => '(demo_[a-z_]+)'/", $step, $matches);
            foreach ($matches[1] as $target) {
                self::assertContains($target, $seeded, "Unknown demo relation target {$target}");
                $targets[] = $target;
            }
            if (preg_match("/'slug' => '(demo_[a-z_]+)'/", $step, $resource)) {
                $seeded[] = $resource[1];
            }
        }
        self::assertContains('demo_articles', $targets);
        self::assertStringContainsString("request('POST', '/admin/api/resources/' . \$authors['id'] . '/fields'", $script);
    }
}
