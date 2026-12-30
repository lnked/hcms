<?php

declare(strict_types=1);

namespace Cms\Http;

final class Response
{
    /** @var resource|null Shared by header variants, consumed once by send(). */
    private mixed $stream = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $status = 200): self
    {
        return new self(
            $status,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    public static function data(mixed $data, int $status = 200): self
    {
        return self::json(['data' => $data], $status);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    public static function error(string $code, string $message, int $status, array $fields = []): self
    {
        $error = [
            'code' => $code,
            'message' => $message,
        ];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return self::json(['error' => $error], $status);
    }

    public static function tooManyRequests(int $retryAfter, int $limit = 0): self
    {
        $response = self::error('TOO_MANY_REQUESTS', 'Too many requests', 429);
        $headers = $response->headers + ['Retry-After' => (string) $retryAfter];
        if ($limit > 0) {
            $headers['X-RateLimit-Limit'] = (string) $limit;
            $headers['X-RateLimit-Remaining'] = '0';
        }

        return new self(
            $response->status,
            $response->body,
            $headers,
        );
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200, string $contentType = 'text/plain; charset=utf-8'): self
    {
        return new self($status, $text, ['Content-Type' => $contentType]);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, '', ['Location' => $location]);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function file(string $path, array $headers): ?self
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }

        return self::stream($stream, $headers);
    }

    /**
     * @param resource $stream
     * @param array<string, string> $headers
     */
    public static function stream($stream, array $headers): ?self
    {
        $stat = fstat($stream);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($stream);

            return null;
        }

        $headers['Content-Length'] = (string) $stat['size'];
        $response = new self(200, '', $headers);
        $response->stream = $stream;

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): self
    {
        $response = new self($this->status, $this->body, $headers + $this->headers);
        $response->stream = $this->stream;

        return $response;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->stream === null) {
            echo $this->body;
        } else {
            $previous = ignore_user_abort(true);
            try {
                while (!connection_aborted() && !feof($this->stream)) {
                    $chunk = fread($this->stream, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                fclose($this->stream);
                ignore_user_abort((bool) $previous);
            }
        }

        // Let long-running shutdown work (updates) continue after the client gets the body.
        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
        }
    }
}
