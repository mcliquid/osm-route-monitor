<?php

declare(strict_types=1);

namespace App\Http;

use InvalidArgumentException;

final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            self::assertHeader($name, $value);
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($status, $body, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** JSON with HEX escaping so the output is safe inside HTML contexts (ARCHITECTURE section 9). */
    public static function json(mixed $data, int $status = 200): self
    {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        return new self($status, json_encode($data, $flags), ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    /** Redirect to a path on this site. Absolute and protocol-relative URLs are refused. */
    public static function redirect(string $path, int $status = 303): self
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            throw new InvalidArgumentException('Redirects are limited to local paths.');
        }

        return new self($status, '', ['Location' => $path]);
    }

    public static function empty(int $status = 204): self
    {
        return new self($status);
    }

    /** File download; the file name is reduced to a safe ASCII subset. */
    public static function download(string $body, string $contentType, string $filename): self
    {
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename), '._');

        return new self(200, $body, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . ($safe === '' ? 'download' : $safe) . '"',
            'Content-Length' => (string) strlen($body),
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = [];
        foreach ($this->headers as $existing => $existingValue) {
            if (strcasecmp($existing, $name) !== 0) {
                $headers[$existing] = $existingValue;
            }
        }
        $headers[$name] = $value;

        return new self($this->status, $this->body, $headers);
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $existing => $value) {
            if (strcasecmp($existing, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }

    private static function assertHeader(string $name, string $value): void
    {
        if (preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1 || preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid HTTP header.');
        }
    }
}
