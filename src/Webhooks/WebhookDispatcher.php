<?php

declare(strict_types=1);

namespace Cms\Webhooks;

use Cms\Security\HmacSignature;

final class WebhookDispatcher
{
    private const TIMEOUT_SECONDS = 5;
    private const RETRY_DELAYS = [1 => 1, 2 => 2];
    private const ERROR_LIMIT = 500;
    public const DEFAULT_LIMIT = 10;

    /** @var callable(string, string, array<string, string>): array{status: ?int, body: string, error: ?string, durationMs: int} */
    private $httpClient;

    /**
     * @param (callable(string, string, array<string, string>): array{status: ?int, body: string, error: ?string, durationMs: int})|null $httpClient
     */
    public function __construct(
        private readonly WebhookRepository $webhooks,
        ?callable $httpClient = null,
    ) {
        $this->httpClient = $httpClient ?? [$this, 'defaultHttpClient'];
    }

    public static function signatureHeader(string $body, string $secret): string
    {
        return HmacSignature::header($body, $secret);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function dispatchAfterResponse(string $event, array $payload, ?int $resourceId = null): void
    {
        $this->dispatch($event, $payload, $resourceId);
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(string $event, array $payload, ?int $resourceId = null): void
    {
        try {
            $targets = [];
            foreach ($this->webhooks->findActiveForResource($resourceId) as $webhook) {
                if ($this->matchesEvent($webhook, $event)) {
                    $targets[(int) $webhook['id']] = self::targetHash($webhook);
                }
            }
            if ($targets !== []) {
                $entryId = $payload['entryId'] ?? $payload['entry']['id'] ?? null;
                $objectKey = ($resourceId ?? $payload['resourceId'] ?? 0) . ':' . ($entryId ?? 'resource');
                $this->webhooks->enqueue($targets, $event, $payload, $objectKey);
            }
        } catch (\Throwable $e) {
            // The content mutation has already committed. Do not invite duplicate writes
            // or expose endpoint credentials and payloads in exception messages.
            error_log('Webhook enqueue failed: ' . $e::class);
        }
    }

    /** @param array<string, mixed> $webhook */
    private static function targetHash(array $webhook): string
    {
        return hash('sha256', json_encode([
            $webhook['url'], $webhook['resource_id'], $webhook['payload_mode'], $webhook['preset'],
            $webhook['headers_json'], $webhook['secret'],
        ], JSON_THROW_ON_ERROR));
    }

    public function runDue(int $limit = self::DEFAULT_LIMIT): int
    {
        $processed = 0;
        while ($processed < $limit && ($job = $this->webhooks->claimDue()) !== null) {
            $this->process($job);
            ++$processed;
        }

        return $processed;
    }

    /** @param array<string, mixed> $job */
    private function process(array $job): void
    {
        $webhook = $this->webhooks->find((int) $job['webhook_id']);
        $event = (string) $job['event'];
        $attempt = (int) $job['attempt'];
        $retry = self::RETRY_DELAYS[$attempt] ?? null;
        $result = ['status' => 'failed', 'duration_ms' => null, 'response_code' => null, 'error_message' => null];
        if (
            $webhook === null || $webhook['status'] !== 'active'
            || !$this->matchesEvent($webhook, $event) || self::targetHash($webhook) !== $job['target_hash']
        ) {
            $result['error_message'] = 'Webhook disabled or configuration changed';
            $retry = null;
        } elseif ($job['interrupted']) {
            $result['error_message'] = 'Delivery lease expired, result unknown';
        } else {
            $payload = json_decode((string) $job['payload'], true, flags: JSON_THROW_ON_ERROR);
            [$body, $headers] = $this->prepare($webhook, $event, $payload, (string) $job['id'], (string) $job['event_id']);
            if (!$this->webhooks->renewLease((int) $job['id'], (string) $job['lease_token'])) {
                return;
            }
            $result = $this->send((string) $webhook['url'], $body, $headers);
        }
        $this->webhooks->finishAttempt($job, $result, $result['status'] === 'success' ? null : $retry);
    }

    /**
     * Single attempt used by the admin test endpoint (no retries / no shutdown).
     *
     * @param array<string, mixed> $webhook
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function deliverOnce(array $webhook, string $event, array $payload, int $attempt = 1): array
    {
        $pending = $this->webhooks->createDelivery([
            'webhook_id' => (int) $webhook['id'],
            'event' => $event,
            'payload' => $payload,
            'response_code' => null,
            'duration_ms' => null,
            'attempt' => $attempt,
            'status' => 'pending',
            'error_message' => null,
        ]);

        [$body, $headers] = $this->prepare($webhook, $event, $payload, (string) $pending['id']);

        return $this->webhooks->updateDelivery(
            (int) $pending['id'],
            $this->send((string) $webhook['url'], $body, $headers),
        );
    }

    /**
     * @param array<string, mixed> $webhook
     * @param array<string, mixed> $payload
     * @return array{string, array<string, string>}
     */
    private function prepare(
        array $webhook,
        string $event,
        array $payload,
        string $deliveryId,
        ?string $eventId = null,
    ): array {
        $bodyEnc = WebhookPresets::encodeBody(
            WebhookPresets::normalizePayloadMode(
                \is_string($webhook['payload_mode'] ?? null) ? $webhook['payload_mode'] : null,
                \is_string($webhook['preset'] ?? null) ? $webhook['preset'] : null,
            ),
            $payload,
        );
        $body = $bodyEnc['body'];
        $headers = [
            'Content-Type' => $bodyEnc['contentType'],
            'X-HCMS-Event' => $event,
            'X-HCMS-Signature' => self::signatureHeader($body, (string) $webhook['secret']),
            'X-HCMS-Delivery-Id' => $deliveryId,
            'User-Agent' => 'HCMS-Webhooks/1.0',
        ];
        if ($eventId !== null) {
            $headers['X-HCMS-Event-Id'] = $eventId;
        }
        $extra = $webhook['headers_json'] ?? null;
        if (\is_string($extra)) {
            $decoded = json_decode($extra, true);
            $extra = \is_array($decoded) ? $decoded : [];
        }
        if (\is_array($extra)) {
            foreach ($extra as $name => $value) {
                if (!\is_string($name) || !\is_string($value) || $name === '' || str_starts_with(strtolower($name), 'x-hcms-')) {
                    continue;
                }
                $headers[$name] = $value;
            }
        }

        return [$body, $headers];
    }

    /**
     * @param array<string, string> $headers
     * @return array{response_code: ?int, duration_ms: int, status: string, error_message: ?string}
     */
    private function send(string $url, string $body, array $headers): array
    {
        $result = ($this->httpClient)($url, $body, $headers);
        $ok = $result['status'] !== null && $result['status'] >= 200 && $result['status'] < 300;
        $error = $ok ? null : ($result['error'] ?? ('HTTP ' . ($result['status'] ?? 'n/a')));
        if ($error !== null && mb_strlen($error) > self::ERROR_LIMIT) {
            $error = mb_substr($error, 0, self::ERROR_LIMIT - \strlen('...')) . '...';
        }

        return [
            'response_code' => $result['status'],
            'duration_ms' => $result['durationMs'],
            'status' => $ok ? 'success' : 'failed',
            'error_message' => $error,
        ];
    }

    /**
     * @param array<string, mixed> $webhook
     */
    private function matchesEvent(array $webhook, string $event): bool
    {
        $events = $webhook['events'];
        if (\is_string($events)) {
            $decoded = json_decode($events, true);
            $events = \is_array($decoded) ? $decoded : [];
        }
        if (!\is_array($events)) {
            return false;
        }

        return \in_array($event, $events, true);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: ?int, body: string, error: ?string, durationMs: int}
     */
    private function defaultHttpClient(string $url, string $body, array $headers): array
    {
        $started = hrtime(true);
        if (\function_exists('curl_init')) {
            return $this->curlRequest($url, $body, $headers, $started);
        }

        return $this->streamRequest($url, $body, $headers, $started);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: ?int, body: string, error: ?string, durationMs: int}
     */
    private function curlRequest(string $url, string $body, array $headers, int $started): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'status' => null,
                'body' => '',
                'error' => 'curl_init failed',
                'durationMs' => $this->elapsedMs($started),
            ];
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $responseBody = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = $errno !== 0 ? curl_error($ch) : null;
        curl_close($ch);

        return [
            'status' => $status > 0 ? $status : null,
            'body' => \is_string($responseBody) ? $responseBody : '',
            'error' => $error !== null && $error !== '' ? $error : null,
            'durationMs' => $this->elapsedMs($started),
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: ?int, body: string, error: ?string, durationMs: int}
     */
    private function streamRequest(string $url, string $body, array $headers, int $started): array
    {
        $headerBlob = '';
        foreach ($headers as $name => $value) {
            $headerBlob .= $name . ': ' . $value . "\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => $headerBlob,
                'content' => $body,
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        $status = null;
        $responseHeaders = \function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : null;
        if (!\is_array($responseHeaders)) {
            $responseHeaders = [];
        }
        if ($responseHeaders !== [] && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $m) === 1) {
            $status = (int) $m[1];
        }

        if ($raw === false) {
            return [
                'status' => $status,
                'body' => '',
                'error' => 'request failed',
                'durationMs' => $this->elapsedMs($started),
            ];
        }

        return [
            'status' => $status,
            'body' => $raw,
            'error' => null,
            'durationMs' => $this->elapsedMs($started),
        ];
    }

    private function elapsedMs(int $started): int
    {
        return (int) max(0, (hrtime(true) - $started) / 1_000_000);
    }
}
