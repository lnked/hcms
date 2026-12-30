<?php

declare(strict_types=1);

namespace Cms\Resources;

use InvalidArgumentException;
use RuntimeException;

/** Owns the temporary file until the completed export is handed to the HTTP response. */
final class ExportFile
{
    /** @var resource|null */
    private mixed $stream;
    private int $size = 0;

    public function __construct(
        public readonly string $filename,
        public readonly string $contentType,
        private readonly ?int $maxBytes = null,
    ) {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Failed to create temporary export');
        }
        $this->stream = $stream;
    }

    public function __destruct()
    {
        if (\is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public function checkSpace(int $bytes): void
    {
        if ($this->maxBytes !== null && $bytes > $this->maxBytes - $this->size) {
            throw new InvalidArgumentException('Export package exceeds 50MB limit');
        }
    }

    public function write(string $data): void
    {
        $length = \strlen($data);
        $this->checkSpace($length);
        if ($this->stream === null || fwrite($this->stream, $data) !== $length) {
            throw new RuntimeException('Failed to write temporary export');
        }
        $this->size += $length;
    }

    public static function json(mixed $value, int $indent = 0): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new InvalidArgumentException('Failed to encode JSON export');
        }
        $prefix = str_repeat('    ', $indent);

        return $prefix . str_replace("\n", "\n" . $prefix, $json);
    }

    /** @return resource */
    public function takeStream()
    {
        $stream = $this->stream;
        if ($stream === null || !fflush($stream) || !rewind($stream)) {
            throw new RuntimeException('Failed to rewind temporary export');
        }
        $this->stream = null;

        return $stream;
    }

    /** @return array{body: string, contentType: string, filename: string} */
    public function contents(): array
    {
        $stream = $this->takeStream();
        try {
            $body = stream_get_contents($stream);
            if ($body === false || \strlen($body) !== $this->size) {
                throw new RuntimeException('Failed to read temporary export');
            }

            return ['body' => $body, 'contentType' => $this->contentType, 'filename' => $this->filename];
        } finally {
            fclose($stream);
        }
    }
}
