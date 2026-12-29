<?php

declare(strict_types=1);

namespace Cms\Api;

use Throwable;

/** Isolate serialization failures until a caller requests the affected entry. */
final readonly class EntryBatch
{
    /** @param array<int, array<string, mixed>|Throwable> $entries */
    public function __construct(private array $entries = [])
    {
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        $entry = $this->entries[$id] ?? null;
        if ($entry instanceof Throwable) {
            throw $entry;
        }

        return $entry;
    }
}
