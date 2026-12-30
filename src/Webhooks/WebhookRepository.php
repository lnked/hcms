<?php

declare(strict_types=1);

namespace Cms\Webhooks;

use Cms\Database\Connection;
use RuntimeException;

final class WebhookRepository
{
    private const MILLISECONDS = 1000;
    private const TOKEN_BYTES = 16;
    private const LEASE_SECONDS = 30;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @param (\Closure(): float)|null $clock */
    public function __construct(private readonly Connection $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    private function nowMs(): int
    {
        return (int) ceil(($this->clock)() * self::MILLISECONDS);
    }

    /**
     * One statement commits every matching subscription together. A NULL first_delivery_id
     * means that this row's own id determines the event's position in the queue.
     *
     * @param array<int, string> $targets Webhook id => destination fingerprint.
     * @param array<string, mixed> $payload
     */
    public function enqueue(array $targets, string $event, array $payload, string $objectKey): void
    {
        $eventId = bin2hex(random_bytes(self::TOKEN_BYTES));
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = $this->nowMs();
        $created = date('Y-m-d H:i:s');
        $rows = [];
        $params = [];
        foreach ($targets as $id => $hash) {
            $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, 1)';
            array_push($params, $id, $event, $json, $eventId, $objectKey, $now, $hash, $created);
        }
        $this->db->execute(
            'INSERT INTO cms_webhook_deliveries
                (webhook_id, event, payload, event_id, object_key, available_at, target_hash, created_at, attempt)
             VALUES ' . implode(',', $rows),
            $params,
        );
    }

    /**
     * available_at is the earliest start time, or the expiry while leased (Unix ms).
     * A previous token means the attempt may already have reached the recipient.
     *
     * @return array<string, mixed>|null
     */
    public function claimDue(): ?array
    {
        $now = $this->nowMs();
        $row = $this->db->selectOne(
            "SELECT d.* FROM cms_webhook_deliveries d
             WHERE d.status = 'pending' AND d.available_at <= :now
               AND NOT EXISTS (
                   SELECT 1 FROM cms_webhook_deliveries earlier
                   WHERE earlier.webhook_id = d.webhook_id AND earlier.object_key = d.object_key
                     AND earlier.status = 'pending'
                     AND COALESCE(earlier.first_delivery_id, earlier.id) < COALESCE(d.first_delivery_id, d.id)
               )
             ORDER BY d.available_at, d.id LIMIT 1",
            ['now' => $now],
        );
        if ($row === null) {
            return null;
        }
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $changed = $this->db->execute(
            "UPDATE cms_webhook_deliveries SET lease_token = :token, available_at = :expires
             WHERE id = :id AND status = 'pending' AND available_at = :observed",
            [
                'id' => $row['id'],
                'observed' => $row['available_at'],
                'expires' => $now + self::LEASE_SECONDS * self::MILLISECONDS,
                'token' => $token,
            ],
        );
        if ($changed === 0) {
            return null;
        }
        $row['interrupted'] = $row['lease_token'] !== null;
        $row['lease_token'] = $token;

        return $row;
    }

    public function renewLease(int $id, string $token): bool
    {
        $now = $this->nowMs();
        // Advance by at least one millisecond even on the same clock tick.
        // MySQL reports zero affected rows for an unchanged expiry.
        $expiry = $now + self::LEASE_SECONDS * self::MILLISECONDS;

        return $this->db->execute(
            "UPDATE cms_webhook_deliveries
             SET available_at = CASE WHEN available_at >= :expiry THEN available_at + 1 ELSE :new_expiry END
             WHERE id = :id AND status = 'pending' AND lease_token = :token AND available_at > :now",
            [
                'id' => $id,
                'token' => $token,
                'now' => $now,
                'expiry' => $expiry,
                'new_expiry' => $expiry,
            ],
        ) === 1;
    }

    /**
     * Commit the acknowledgement and successor atomically so later events never
     * see a gap between attempts. An expired owner cannot complete a reclaimed row.
     *
     * @param array<string, mixed> $job
     * @param array{response_code: ?int, duration_ms: ?int, status: string, error_message: ?string} $result
     */
    public function finishAttempt(array $job, array $result, ?int $retryAfterSeconds): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $changed = $this->db->execute(
                "UPDATE cms_webhook_deliveries
                 SET response_code = :response_code, duration_ms = :duration_ms, status = :status,
                     error_message = :error_message, lease_token = NULL, available_at = NULL
                 WHERE id = :id AND status = 'pending' AND lease_token = :token",
                [...$result, 'id' => $job['id'], 'token' => $job['lease_token']],
            );
            if ($changed === 1 && $retryAfterSeconds !== null) {
                $this->db->execute(
                    'INSERT INTO cms_webhook_deliveries
                        (webhook_id, event, payload, attempt, event_id, object_key, first_delivery_id,
                         target_hash, available_at, created_at)
                     SELECT webhook_id, event, payload, attempt + 1, event_id, object_key, COALESCE(first_delivery_id, id),
                            target_hash, :due, :created
                     FROM cms_webhook_deliveries WHERE id = :id',
                    [
                        'due' => $this->nowMs() + $retryAfterSeconds * self::MILLISECONDS,
                        'created' => date('Y-m-d H:i:s'),
                        'id' => $job['id'],
                    ],
                );
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->select(
            'SELECT id, name, url, secret, events, resource_id, status, preset, payload_mode, headers_json, created_at, updated_at
             FROM cms_webhooks
             ORDER BY id DESC',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->selectOne(
            'SELECT id, name, url, secret, events, resource_id, status, preset, payload_mode, headers_json, created_at, updated_at
             FROM cms_webhooks WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Active webhooks that may match an event (event filter applied in PHP after JSON decode).
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveForResource(?int $resourceId): array
    {
        if ($resourceId === null) {
            return $this->db->select(
                "SELECT id, name, url, secret, events, resource_id, status, preset, payload_mode, headers_json, created_at, updated_at
                 FROM cms_webhooks
                 WHERE status = 'active' AND resource_id IS NULL
                 ORDER BY id ASC",
            );
        }

        return $this->db->select(
            "SELECT id, name, url, secret, events, resource_id, status, preset, payload_mode, headers_json, created_at, updated_at
             FROM cms_webhooks
             WHERE status = 'active'
               AND (resource_id IS NULL OR resource_id = :resource_id)
             ORDER BY id ASC",
            ['resource_id' => $resourceId],
        );
    }

    /**
     * @param array{
     *   name: string,
     *   url: string,
     *   secret: string,
     *   events: list<string>,
     *   resource_id: int|null,
     *   status: string,
     *   preset: ?string,
     *   payload_mode: string,
     *   headers_json: ?string
     * } $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO cms_webhooks
             (name, url, secret, events, resource_id, status, preset, payload_mode, headers_json, created_at, updated_at)
             VALUES (:name, :url, :secret, :events, :resource_id, :status, :preset, :payload_mode, :headers_json, :created_at, :updated_at)',
            [
                'name' => $data['name'],
                'url' => $data['url'],
                'secret' => $data['secret'],
                'events' => json_encode($data['events'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'resource_id' => $data['resource_id'],
                'status' => $data['status'],
                'preset' => $data['preset'],
                'payload_mode' => $data['payload_mode'],
                'headers_json' => $data['headers_json'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $row = $this->find((int) $this->db->lastInsertId());
        if ($row === null) {
            throw new RuntimeException('Failed to create webhook');
        }

        return $row;
    }

    /**
     * @param array{
     *   name?: string,
     *   url?: string,
     *   secret?: string,
     *   events?: list<string>,
     *   resource_id?: int|null,
     *   status?: string,
     *   preset?: ?string,
     *   payload_mode?: string,
     *   headers_json?: ?string
     * } $data
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing = $this->find($id);
        if ($existing === null) {
            throw new RuntimeException('Webhook not found', 404);
        }

        $events = $existing['events'];
        if (\array_key_exists('events', $data)) {
            $events = json_encode($data['events'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } elseif (!\is_string($events)) {
            $events = json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $this->db->execute(
            'UPDATE cms_webhooks
             SET name = :name,
                 url = :url,
                 secret = :secret,
                 events = :events,
                 resource_id = :resource_id,
                 status = :status,
                 preset = :preset,
                 payload_mode = :payload_mode,
                 headers_json = :headers_json,
                 updated_at = :updated_at
             WHERE id = :id',
            [
                'id' => $id,
                'name' => $data['name'] ?? $existing['name'],
                'url' => $data['url'] ?? $existing['url'],
                'secret' => $data['secret'] ?? $existing['secret'],
                'events' => $events,
                'resource_id' => \array_key_exists('resource_id', $data)
                    ? $data['resource_id']
                    : $existing['resource_id'],
                'status' => $data['status'] ?? $existing['status'],
                'preset' => \array_key_exists('preset', $data) ? $data['preset'] : $existing['preset'],
                'payload_mode' => $data['payload_mode'] ?? $existing['payload_mode'] ?? WebhookPresets::PAYLOAD_HCMS,
                'headers_json' => \array_key_exists('headers_json', $data)
                    ? $data['headers_json']
                    : ($existing['headers_json'] ?? null),
                'updated_at' => date('Y-m-d H:i:s'),
            ],
        );

        $row = $this->find($id);
        if ($row === null) {
            throw new RuntimeException('Webhook not found after update', 404);
        }

        return $row;
    }

    public function delete(int $id): void
    {
        $affected = $this->db->execute('DELETE FROM cms_webhooks WHERE id = :id', ['id' => $id]);
        if ($affected === 0) {
            throw new RuntimeException('Webhook not found', 404);
        }
    }

    /**
     * @param array{
     *   webhook_id: int,
     *   event: string,
     *   payload: array<string, mixed>,
     *   response_code: int|null,
     *   duration_ms: int|null,
     *   attempt: int,
     *   status: string,
     *   error_message: string|null
     * } $data
     * @return array<string, mixed>
     */
    public function createDelivery(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO cms_webhook_deliveries
             (webhook_id, event, payload, response_code, duration_ms, attempt, status, error_message, created_at)
             VALUES
             (:webhook_id, :event, :payload, :response_code, :duration_ms, :attempt, :status, :error_message, :created_at)',
            [
                'webhook_id' => $data['webhook_id'],
                'event' => $data['event'],
                'payload' => json_encode($data['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'response_code' => $data['response_code'],
                'duration_ms' => $data['duration_ms'],
                'attempt' => $data['attempt'],
                'status' => $data['status'],
                'error_message' => $data['error_message'],
                'created_at' => $now,
            ],
        );

        $row = $this->findDelivery((int) $this->db->lastInsertId());
        if ($row === null) {
            throw new RuntimeException('Failed to create webhook delivery');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findDelivery(int $id): ?array
    {
        return $this->db->selectOne(
            'SELECT id, webhook_id, event, payload, response_code, duration_ms, attempt, status, error_message, created_at
             FROM cms_webhook_deliveries WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * @param array{
     *   response_code: int|null,
     *   duration_ms: int|null,
     *   status: string,
     *   error_message: string|null
     * } $data
     * @return array<string, mixed>
     */
    public function updateDelivery(int $id, array $data): array
    {
        $this->db->execute(
            'UPDATE cms_webhook_deliveries
             SET response_code = :response_code,
                 duration_ms = :duration_ms,
                 status = :status,
                 error_message = :error_message
             WHERE id = :id',
            [
                'id' => $id,
                'response_code' => $data['response_code'],
                'duration_ms' => $data['duration_ms'],
                'status' => $data['status'],
                'error_message' => $data['error_message'],
            ],
        );

        $row = $this->findDelivery($id);
        if ($row === null) {
            throw new RuntimeException('Webhook delivery not found after update', 404);
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function deliveriesForWebhook(int $webhookId, int $limit = 50): array
    {
        return $this->db->select(
            'SELECT id, webhook_id, event, payload, response_code, duration_ms, attempt, status, error_message, created_at
             FROM cms_webhook_deliveries
             WHERE webhook_id = :webhook_id
             ORDER BY id DESC
             LIMIT ' . max(1, min(200, $limit)),
            ['webhook_id' => $webhookId],
        );
    }
}
