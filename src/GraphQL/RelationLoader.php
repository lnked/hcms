<?php

declare(strict_types=1);

namespace Cms\GraphQL;

use Closure;
use Cms\Api\EntryBatch;
use Cms\Api\QueryEngine;
use Cms\Core\Exception\NotFoundException;
use GraphQL\Deferred;
use GraphQL\Error\Error;
use GraphQL\Executor\Promise\Adapter\SyncPromiseQueue;
use GraphQL\Type\Definition\ResolveInfo;

/** One instance per execution. Only sibling resolvers share pending reads. */
final class RelationLoader
{
    /** @var array<string, array{ids: array<int, true>, result: Deferred}> */
    private array $pending = [];

    /** @var array<string, array<string, Error>> */
    private array $denied = [];

    public readonly bool $canDefer;

    public function __construct()
    {
        $this->canDefer = SyncPromiseQueue::isEmpty();
    }

    public function finishPending(): void
    {
        if ($this->canDefer && $this->pending !== []) {
            SyncPromiseQueue::run();
        }
    }

    public function cancelPending(): void
    {
        $this->pending = [];
        if ($this->canDefer && !SyncPromiseQueue::isEmpty()) {
            SyncPromiseQueue::run();
        }
    }

    /**
     * @param list<int> $ids
     * @param Closure(): void $authorize
     */
    public function load(QueryEngine $query, string $key, array $ids, ResolveInfo $info, Closure $authorize): Deferred
    {
        if (!isset($this->pending[$key])) {
            // A later non-null root field can abort execution before Deferred runs.
            // Report denials now, sharing them only within the current mutation field.
            $scope = $info->operation->operation === 'mutation' ? (string) $info->path[0] : '';
            if (isset($this->denied[$scope][$key])) {
                throw $this->denied[$scope][$key];
            }
            try {
                $authorize();
            } catch (Error $error) {
                $this->denied[$scope][$key] = $error;

                throw $error;
            }
            $this->pending[$key] = [
                'ids' => [],
                'result' => new Deferred(function () use ($query, $key): EntryBatch {
                    if (!isset($this->pending[$key])) {
                        return new EntryBatch();
                    }
                    $ids = array_keys($this->pending[$key]['ids']);
                    unset($this->pending[$key]);

                    return self::read($query, $key, $ids);
                }),
            ];
        }
        foreach ($ids as $id) {
            $this->pending[$key]['ids'][$id] = true;
        }

        return $this->pending[$key]['result'];
    }

    /** @param list<int> $ids */
    public static function read(QueryEngine $query, string $key, array $ids): EntryBatch
    {
        try {
            return $query->findMany($key, $ids, ['public' => true]);
        } catch (NotFoundException) {
            return new EntryBatch();
        }
    }
}
