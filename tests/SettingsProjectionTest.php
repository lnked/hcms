<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Core\Settings;
use Cms\Database\Connection;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class SettingsProjectionTest extends TestCase
{
    public function testFailedWriteDoesNotChangeProjectionAndFailedReloadIsNotCached(): void
    {
        $db = new Connection(new PDO('sqlite::memory:'));
        $db->execRaw("CREATE TABLE cms_settings (
            `key` TEXT PRIMARY KEY, value_json TEXT CHECK (value_json <> 'false'), updated_at TEXT
        )");
        $settings = new Settings($db);
        $settings->set('flag', true);
        $settings->preload(['flag']);
        try {
            $settings->set('flag', false);
            self::fail('Expected CHECK constraint violation');
        } catch (PDOException) {
            self::assertTrue($settings->get('flag'));
        }
        $db->execRaw('ALTER TABLE cms_settings RENAME TO old_settings');
        try {
            $settings->preload(['flag']);
            self::fail('Expected a failed projection');
        } catch (PDOException) {
            $db->execRaw('ALTER TABLE old_settings RENAME TO cms_settings');
        }
        $db->execRaw("UPDATE cms_settings SET value_json = 'null'");
        self::assertNull($settings->get('flag'));
    }
}
