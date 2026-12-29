<?php

declare(strict_types=1);

namespace Cms\GraphQL;

use Closure;
use Cms\Api\EntryBatch;
use Cms\Api\QueryEngine;
use Cms\Core\Exception\NotFoundException;
use GraphQL\Deferred;

/** One instance per execution. Only sibling resolvers share pending reads. */
final class RelationLoader
{
    /** @var array<string, array{ids: array<int, true>, result: Deferred}> */
    private array $pending = [];

    /**
     * @param list<int> $ids
     * @param Closure(): void $authorize
     */
    public function load(QueryEngine $query, string $key, array $ids, Closure $authorize): Deferred
    {
        if (!isset($this->pending[$key])) {
            $this->pending[$key] = [
                'ids' => [],
                'result' => new Deferred(function () use ($query, $key, $authorize): EntryBatch {
                    // Later levels and serial mutation fields must see fresh data.
                    $ids = array_keys($this->pending[$key]['ids']);
                    unset($this->pending[$key]);
                    $authorize();
                    try {
                        return $query->findMany($key, $ids, ['public' => true]);
                    } catch (NotFoundException) {
                        return new EntryBatch();
                    }
                }),
            ];
        }
        foreach ($ids as $id) {
            $this->pending[$key]['ids'][$id] = true;
        }

        return $this->pending[$key]['result'];
    }
}
