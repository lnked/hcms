<?php

declare(strict_types=1);

namespace Cms\Tests\Backup;

use RuntimeException;

final class FailingDriverFactory
{
    public function make(string $provider): self
    {
        return $this;
    }

    public function connected(): bool
    {
        return true;
    }

    public function upload(string $localPath, string $destKey): never
    {
        throw new RuntimeException("upload failed: \xff");
    }
}
