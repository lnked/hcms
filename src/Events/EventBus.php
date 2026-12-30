<?php

declare(strict_types=1);

namespace Cms\Events;

/**
 * Sync in-process domain event dispatcher.
 * Controllers dispatch here; outbound webhooks (and future listeners) subscribe.
 */
final class EventBus
{
    /** @var list<callable(string, array<string, mixed>, ?int): void> */
    private array $listeners = [];

    /** @var list<callable(string, array<string, mixed>, ?int): void> */
    private array $beforeResponse = [];

    /**
     * Persist work synchronously, even when regular listeners are deferred.
     *
     * @param callable(string, array<string, mixed>, ?int): void $listener
     */
    public function listenBeforeResponse(callable $listener): void
    {
        $this->beforeResponse[] = $listener;
    }

    /**
     * @param callable(string, array<string, mixed>, ?int): void $listener
     */
    public function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function dispatch(string $event, array $payload, ?int $resourceId = null): void
    {
        $this->persist($event, $payload, $resourceId);
        $this->notify($event, $payload, $resourceId);
    }

    /** @param array<string, mixed> $payload */
    private function persist(string $event, array $payload, ?int $resourceId): void
    {
        foreach ($this->beforeResponse as $listener) {
            $listener($event, $payload, $resourceId);
        }
    }

    /** @param array<string, mixed> $payload */
    private function notify(string $event, array $payload, ?int $resourceId): void
    {
        foreach ($this->listeners as $listener) {
            $listener($event, $payload, $resourceId);
        }
    }

    /**
     * Run listeners after the HTTP response is flushed (shutdown / fastcgi_finish_request).
     *
     * @param array<string, mixed> $payload
     */
    public function dispatchAfterResponse(string $event, array $payload, ?int $resourceId = null): void
    {
        $this->persist($event, $payload, $resourceId);
        if ($this->listeners === []) {
            return;
        }
        register_shutdown_function(function () use ($event, $payload, $resourceId): void {
            if (\function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            $this->notify($event, $payload, $resourceId);
        });
    }
}
