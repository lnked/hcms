<?php

declare(strict_types=1);

namespace Cms\Tests\Backup;

use RuntimeException;

final class BackupTestDriverFactory
{
    public function make(string $provider): self
    {
        return $this;
    }

    public function connected(): bool
    {
        return true;
    }

    public function upload(string $localPath, string $destKey): void
    {
        if (is_file('invalid-utf8')) {
            throw new RuntimeException("upload failed: \xff");
        }
        file_put_contents('uploads.log', $destKey . "\n", FILE_APPEND);
        copy($localPath, 'uploaded.zip');
    }
}
