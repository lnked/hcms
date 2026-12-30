<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Database\Connection;
use Cms\Webhooks\WebhookDispatcher;
use Cms\Webhooks\WebhookRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class WebhookQueueTest extends TestCase
{
    public function testUpgradeLegacyInsertAndConcurrentWorkers(): void
    {
        $dsn = getenv('CMS_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set CMS_TEST_DSN to run MySQL integration tests');
        }
        $connect = static fn (): PDO => new PDO(
            $dsn,
            getenv('CMS_TEST_DB_USER') ?: 'root',
            getenv('CMS_TEST_DB_PASS') ?: '',
            [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $first = $connect();
        $second = $connect();
        $database = 'hcms_queue_test_' . bin2hex(random_bytes(8));
        $first->exec("CREATE DATABASE `$database`");
        try {
            $first->exec("USE `$database`");
            $second->exec("USE `$database`");
            $dir = __DIR__ . '/../../database/migrations/';
            $first->exec('CREATE TABLE cms_resources (id BIGINT UNSIGNED PRIMARY KEY)');
            $first->exec((string) file_get_contents($dir . '005_cms_webhooks.sql'));
            $first->exec(explode(';', (string) file_get_contents($dir . '022_webhooks_presets_field_acl.sql'))[0]);
            $first->exec("INSERT INTO cms_webhooks (name,url,secret,events,created_at,updated_at)
                VALUES ('hook','https://example.test','secret','[\"entry.created\"]',NOW(),NOW())");
            $legacy = "INSERT INTO cms_webhook_deliveries (webhook_id,event,payload,attempt,created_at)
                       VALUES (1,'entry.created','{}',1,NOW())";
            $first->exec($legacy);
            $first->exec((string) file_get_contents($dir . '024_webhook_queue.sql'));
            $first->exec($legacy);

            // Claim and renewal in the same millisecond must still change the MySQL row.
            $clock = static fn (): float => 1000.0;
            $other = new WebhookDispatcher(
                new WebhookRepository(new Connection($second), $clock),
                static fn () => self::fail('Concurrent or legacy delivery'),
            );
            $repo = new WebhookRepository(new Connection($first), $clock);
            $worker = new WebhookDispatcher(
                $repo,
                static function () use ($other): array {
                    self::assertSame(0, $other->runDue());

                    return ['status' => 200, 'body' => '', 'error' => null, 'durationMs' => 1];
                },
            );
            $worker->dispatch('entry.created', ['entry' => ['id' => 1]], 1);
            self::assertSame(1, $worker->runDue());
            self::assertSame(['success', 'pending', 'pending'], array_column($repo->deliveriesForWebhook(1), 'status'));
        } finally {
            $first->exec("DROP DATABASE `$database`");
        }
    }
}
