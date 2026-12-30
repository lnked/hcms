<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Api\QueryEngine;
use Cms\Auth\AuthContext;
use Cms\Auth\TokenGrantRepository;
use Cms\Database\Connection;
use Cms\Events\EventBus;
use Cms\Fields\FieldRepository;
use Cms\Http\Controllers\PublicApiController;
use Cms\Http\Request;
use Cms\Resources\ResourceRepository;
use Cms\Webhooks\WebhookDispatcher;
use Cms\Webhooks\WebhookRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class WebhookDispatcherTest extends TestCase
{
    private Connection $db;
    private int $now = 1000;
    private WebhookRepository $webhooks;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE cms_webhooks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            url TEXT NOT NULL,
            secret TEXT NOT NULL,
            events TEXT NOT NULL,
            resource_id INTEGER NULL,
            status TEXT NOT NULL DEFAULT \'active\',
            preset TEXT NULL,
            payload_mode TEXT NOT NULL DEFAULT \'hcms\',
            headers_json TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE cms_webhook_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            webhook_id INTEGER NOT NULL,
            event TEXT NOT NULL,
            payload TEXT NOT NULL,
            response_code INTEGER NULL,
            duration_ms INTEGER NULL,
            attempt INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT \'pending\',
            error_message TEXT NULL,
            event_id TEXT, object_key TEXT, first_delivery_id INTEGER, available_at INTEGER,
            lease_token TEXT, target_hash TEXT,
            created_at TEXT NOT NULL
        )');
        $this->db = new Connection($pdo);
        $this->webhooks = new WebhookRepository($this->db, fn (): int => $this->now);
    }

    public function testSignatureHeaderFormat(): void
    {
        $header = WebhookDispatcher::signatureHeader('{"x":1}', 'secret');
        $this->assertSame('sha256=' . hash_hmac('sha256', '{"x":1}', 'secret'), $header);
        $this->assertMatchesRegularExpression('/^sha256=[a-f0-9]{64}$/', $header);
    }

    public function testDeliverOnceRecordsSuccessAndSendsSignature(): void
    {
        $webhook = $this->webhooks->create([
            'name' => 'hook',
            'url' => 'https://example.test/hook',
            'secret' => 'whsec',
            'events' => ['entry.created'],
            'resource_id' => null,
            'status' => 'active',
            'preset' => null,
            'payload_mode' => 'hcms',
            'headers_json' => null,
        ]);

        $captured = [];
        $dispatcher = new WebhookDispatcher(
            $this->webhooks,
            function (string $url, string $body, array $headers) use (&$captured): array {
                $captured = ['url' => $url, 'body' => $body, 'headers' => $headers];

                return [
                    'status' => 200,
                    'body' => 'ok',
                    'error' => null,
                    'durationMs' => 12,
                ];
            },
        );

        $payload = ['id' => 7, 'title' => 'Hi'];
        $delivery = $dispatcher->deliverOnce($webhook, 'entry.created', $payload);

        $this->assertSame('success', $delivery['status']);
        $this->assertSame(200, (int) $delivery['response_code']);
        $this->assertSame(12, (int) $delivery['duration_ms']);

        $expectedBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertSame('https://example.test/hook', $captured['url']);
        $this->assertSame($expectedBody, $captured['body']);
        $this->assertSame(
            WebhookDispatcher::signatureHeader((string) $expectedBody, 'whsec'),
            $captured['headers']['X-HCMS-Signature'],
        );
        $this->assertSame('entry.created', $captured['headers']['X-HCMS-Event']);
        $this->assertArrayHasKey('X-HCMS-Delivery-Id', $captured['headers']);
    }

    public function testDispatchSkipsNonMatchingEvents(): void
    {
        $this->webhooks->create([
            'name' => 'hook',
            'url' => 'https://example.test/hook',
            'secret' => 'whsec',
            'events' => ['entry.created'],
            'resource_id' => null,
            'status' => 'active',
            'preset' => null,
            'payload_mode' => 'hcms',
            'headers_json' => null,
        ]);

        $calls = 0;
        $dispatcher = new WebhookDispatcher(
            $this->webhooks,
            function () use (&$calls): array {
                $calls++;

                return [
                    'status' => 200,
                    'body' => '',
                    'error' => null,
                    'durationMs' => 1,
                ];
            },
        );

        $dispatcher->dispatch('entry.updated', ['id' => 1]);
        $this->assertSame(0, $calls);
        $this->assertSame([], $this->webhooks->deliveriesForWebhook(1));
    }

    private function subscribe(int $count = 1): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->webhooks->create([
                'name' => 'hook',
                'url' => 'https://example.test/hook/' . $i,
                'secret' => 'whsec',
                'events' => ['entry.created', 'entry.updated', 'entry.deleted', 'resource.published'],
                'resource_id' => null,
                'status' => 'active',
                'preset' => null,
                'payload_mode' => 'hcms',
                'headers_json' => null,
            ]);
        }
    }

    public function testRestDeletePersistsAllIntentsBeforeReturningAndRetriesOnlyWhenDue(): void
    {
        $this->subscribe(3);
        $this->db->execRaw("CREATE TABLE cms_resources AS SELECT 1 id, 2 content_type_id, 'posts' slug,
            '/api/posts' endpoint, 'published' status, '{}' settings_json;
            CREATE TABLE cms_content_types AS SELECT 2 id, 'Posts' label, 'posts' slug, 0 is_system;
            CREATE TABLE cms_fields (id INTEGER, content_type_id INTEGER, sort_order INTEGER);
            CREATE TABLE res_posts (id INTEGER PRIMARY KEY, deleted_at TEXT); INSERT INTO res_posts VALUES (7, NULL)");
        $calls = [];
        $dispatcher = new WebhookDispatcher(
            $this->webhooks,
            static function (string $url, string $body, array $headers) use (&$calls): array {
                $calls[] = [$url, $headers['X-HCMS-Event-Id'], $headers['X-HCMS-Delivery-Id']];
                self::assertSame(7, json_decode($body, true)['entryId']);

                return ['status' => null, 'body' => '', 'error' => 'timeout', 'durationMs' => 5000];
            },
        );
        $events = new EventBus();
        $events->listenBeforeResponse($dispatcher->dispatch(...));
        $resources = new ResourceRepository($this->db);
        $controller = new PublicApiController(
            new QueryEngine($this->db, $resources, new FieldRepository($this->db)),
            $resources,
            new TokenGrantRepository($this->db),
            events: $events,
        );
        $request = new Request('DELETE', '/api/v1/posts/7', [], [], null, '', '127.0.0.1', 'test');
        $response = $controller->handle($request, 'posts', '7', new AuthContext(['type' => 'admin'], ['id' => 1]));
        self::assertSame(204, $response->status);
        self::assertSame([], $calls);
        self::assertCount(3, $this->db->select("SELECT id FROM cms_webhook_deliveries WHERE status = 'pending'"));
        self::assertSame(3, $dispatcher->runDue());
        self::assertSame(0, $dispatcher->runDue());
        ++$this->now;
        self::assertSame(3, $dispatcher->runDue());
        ++$this->now;
        self::assertSame(0, $dispatcher->runDue());
        ++$this->now;
        self::assertSame(3, $dispatcher->runDue());
        $this->now += 300;
        self::assertSame(0, $dispatcher->runDue());
        self::assertCount(9, array_unique(array_column($calls, 2)));
        self::assertCount(1, array_unique(array_column($calls, 1)));
        foreach ([1, 2, 3] as $hook) {
            $history = $this->webhooks->deliveriesForWebhook($hook);
            self::assertSame([3, 2, 1], array_column($history, 'attempt'));
            self::assertSame(['failed', 'failed', 'failed'], array_column($history, 'status'));
            self::assertSame(['timeout', 'timeout', 'timeout'], array_column($history, 'error_message'));
        }
    }

    public function testTwoWorkersRespectObjectOrderAcrossRetriesAndIgnoreLegacyPending(): void
    {
        $this->subscribe();
        $this->db->execRaw("INSERT INTO cms_webhook_deliveries (webhook_id, event, payload, attempt, created_at)
            VALUES (1, 'entry.created', '{}', 1, CURRENT_TIMESTAMP)");
        $calls = [];
        $other = new WebhookDispatcher(
            $this->webhooks,
            static function (string $url, string $body, array $headers) use (&$calls): array {
                $payload = json_decode($body, true);
                $calls[] = $headers['X-HCMS-Event'] . ':' . ($payload['entryId'] ?? $payload['entry']['id']);

                return ['status' => 204, 'body' => '', 'error' => null, 'durationMs' => 1];
            },
        );
        $worker = new WebhookDispatcher(
            $this->webhooks,
            static function () use ($other, &$calls): array {
                $calls[] = 'first';
                self::assertSame(1, $other->runDue());

                return ['status' => 503, 'body' => '', 'error' => null, 'durationMs' => 1];
            },
        );
        $worker->dispatch('entry.updated', ['entry' => ['id' => 7]], 1);
        $worker->dispatch('entry.deleted', ['entryId' => 7], 1);
        $worker->dispatch('entry.deleted', ['entryId' => 8], 1);
        self::assertSame(1, $worker->runDue());
        self::assertSame(['first', 'entry.deleted:8'], $calls);
        ++$this->now;
        self::assertSame(1, $other->runDue(1));
        self::assertSame(1, $other->runDue());
        self::assertSame(['first', 'entry.deleted:8', 'entry.updated:7', 'entry.deleted:7'], $calls);
        self::assertSame('pending', $this->webhooks->findDelivery(1)['status']);
    }

    public function testInterruptedAcknowledgementRecoversWithStableIdAndBoundedAttempts(): void
    {
        $this->subscribe();
        $ids = [];
        $dispatcher = new WebhookDispatcher(
            $this->webhooks,
            static function (string $url, string $body, array $headers) use (&$ids): array {
                $ids[] = $headers['X-HCMS-Event-Id'];

                return ['status' => 200, 'body' => '', 'error' => null, 'durationMs' => 1];
            },
        );
        $dispatcher->dispatch('resource.published', ['resourceId' => 1], 1);
        $this->db->execRaw("CREATE TRIGGER interrupt BEFORE UPDATE OF status ON cms_webhook_deliveries
            WHEN NEW.status = 'success' BEGIN SELECT RAISE(ABORT, 'interrupted'); END");
        for ($i = 1; $i <= 3; ++$i) {
            try {
                $dispatcher->runDue();
                self::fail('Simulated crash after sending was not triggered');
            } catch (\PDOException $e) {
                self::assertStringContainsString('interrupted', $e->getMessage());
            }
            self::assertSame(0, $dispatcher->runDue());
            $this->now += 300;
            $dispatcher->runDue();
            self::assertCount($i, $ids);
            $this->now += $i;
        }
        self::assertSame(0, $dispatcher->runDue());
        self::assertCount(1, array_unique($ids));
        $history = $this->webhooks->deliveriesForWebhook(1);
        self::assertSame(['failed', 'failed', 'failed'], array_column($history, 'status'));
    }

    public function testRetargetedOrDisabledWebhookNeverReceivesOldPayload(): void
    {
        $this->subscribe(2);
        $dispatcher = new WebhookDispatcher($this->webhooks, static fn () => self::fail('Unexpected delivery'));
        $dispatcher->dispatch('entry.created', ['entry' => ['id' => 7]], 1);
        $this->webhooks->update(1, ['url' => 'https://other.test']);
        $this->webhooks->update(2, ['status' => 'disabled']);
        $dispatcher->runDue();
        foreach ([1, 2] as $id) {
            self::assertSame(['failed'], array_column($this->webhooks->deliveriesForWebhook($id), 'status'));
        }
    }

    public function testLateWorkerCannotOverwriteRecoveryOrCreateDuplicateRetries(): void
    {
        $this->subscribe();
        $other = new WebhookDispatcher($this->webhooks, static fn () => self::fail('Premature retry'));
        $dispatcher = new WebhookDispatcher($this->webhooks, function () use ($other): array {
            $this->now += 300;
            $other->runDue();

            return ['status' => 200, 'body' => '', 'error' => null, 'durationMs' => 1];
        });
        $dispatcher->dispatch('entry.created', ['entry' => ['id' => 7]], 1);
        $dispatcher->runDue();
        self::assertSame(['pending', 'failed'], array_column($this->webhooks->deliveriesForWebhook(1), 'status'));
    }

    public function testFailedFanoutRollsBackWithoutFailingTheCommittedWrite(): void
    {
        $this->subscribe(2);
        $this->db->execRaw("CREATE TRIGGER interrupt BEFORE INSERT ON cms_webhook_deliveries
            WHEN NEW.webhook_id = 2 BEGIN SELECT RAISE(ABORT, 'interrupted'); END");
        $dispatcher = new WebhookDispatcher($this->webhooks, static fn () => self::fail('Unexpected delivery'));
        $dispatcher->dispatch('entry.created', ['entry' => ['id' => 7]], 1);
        self::assertSame([], $this->webhooks->deliveriesForWebhook(1));
        self::assertFalse($this->db->pdo()->inTransaction());
    }

    public function testStalledWorkerCannotSendUpdateAfterAnotherWorkerDeliveredDelete(): void
    {
        $this->subscribe();
        $sent = [];
        $client = static function (string $url, string $body, array $headers) use (&$sent): array {
            $sent[] = $headers['X-HCMS-Event'];
            $status = $headers['X-HCMS-Event'] === 'entry.deleted' ? 204 : 503;

            return ['status' => $status, 'body' => '', 'error' => null, 'durationMs' => 1];
        };
        $stalled = new WebhookDispatcher($this->webhooks, $client);
        $other = new WebhookDispatcher($this->webhooks, $client);
        $stalled->dispatch('entry.updated', ['entry' => ['id' => 7]], 1);
        $stalled->dispatch('entry.deleted', ['entryId' => 7], 1);
        $job = $this->webhooks->claimDue();
        self::assertNotNull($job);

        $this->now += 31;
        self::assertSame(1, $other->runDue());
        ++$this->now;
        self::assertSame(1, $other->runDue());
        $this->now += 2;
        self::assertSame(2, $other->runDue());

        // Resume the first worker exactly between claimDue() and process().
        (new \ReflectionMethod($stalled, 'process'))->invoke($stalled, $job);
        self::assertSame(['entry.updated', 'entry.updated', 'entry.deleted'], $sent);
    }

    public function testExpiredLeaseCannotBeRevivedEvenBeforeReclaim(): void
    {
        $this->subscribe();
        $worker = new WebhookDispatcher($this->webhooks, static fn () => self::fail('Expired lease sent HTTP'));
        $worker->dispatch('entry.updated', ['entry' => ['id' => 7]], 1);
        $job = $this->webhooks->claimDue();
        self::assertNotNull($job);
        $this->now += 31;
        (new \ReflectionMethod($worker, 'process'))->invoke($worker, $job);
        self::assertSame('pending', $this->webhooks->findDelivery(1)['status']);
    }
}
