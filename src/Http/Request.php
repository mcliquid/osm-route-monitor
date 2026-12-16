<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $headers lower-case header names
     * @param array<string,string> $cookies
     * @param array<string,mixed> $server
     * @param array<string,UploadedFile> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $uri,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly array $server = [],
        public readonly array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $rawUri = isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI']) ? $server['REQUEST_URI'] : '/';
        $path = parse_url($rawUri, PHP_URL_PATH);

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        $cookies = [];
        foreach ($_COOKIE as $name => $value) {
            if (is_string($value)) {
                $cookies[(string) $name] = $value;
            }
        }

        $method = isset($server['REQUEST_METHOD']) && is_string($server['REQUEST_METHOD']) ? $server['REQUEST_METHOD'] : 'GET';

        return new self(
            strtoupper($method),
            self::normalizePath(is_string($path) ? $path : '/'),
            $rawUri,
            $_GET,
            $_POST,
            $headers,
            $cookies,
            $server,
            self::filesFromGlobals(),
        );
    }

    /**
     * Build a request for tests and internal use.
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $headers
     * @param array<string,mixed> $server
     * @param array<string,UploadedFile> $files
     */
    public static function create(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $headers = [],
        array $server = [],
        array $files = [],
    ): self {
        $uri = $path . ($query === [] ? '' : '?' . http_build_query($query));
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }

        return new self(strtoupper($method), self::normalizePath($path), $uri, $query, $post, $lower, [], $server, $files);
    }

    /** @return array<string,UploadedFile> */
    private static function filesFromGlobals(): array
    {
        $files = [];
        foreach ($_FILES as $field => $entry) {
            if (is_array($entry)) {
                $file = UploadedFile::fromPhp($entry);
                if ($file !== null) {
                    $files[(string) $field] = $file;
                }
            }
        }

        return $files;
    }

    public function file(string $key): ?UploadedFile
    {
        return $this->files[$key] ?? null;
    }

    private static function normalizePath(string $path): string
    {
        $decoded = rawurldecode($path);
        if (str_contains($decoded, "\0") || !mb_check_encoding($decoded, 'UTF-8')) {
            return '/_invalid';
        }
        $decoded = '/' . ltrim($decoded, '/');

        return $decoded === '/' ? '/' : rtrim($decoded, '/');
    }

    /** Query parameter as string; null if missing or not a plain string (e.g. "t[]=x"). */
    public function queryString(string $key): ?string
    {
        $value = $this->query[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** POST field as string; null if missing or not a plain string. */
    public function postString(string $key): ?string
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Client address from REMOTE_ADDR only. Forwarding headers are deliberately not trusted.
     */
    public function ip(): string
    {
        $ip = $this->server['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : '0.0.0.0';
    }

    public function isHttps(): bool
    {
        $https = $this->server['HTTPS'] ?? null;

        return is_string($https) && $https !== '' && strtolower($https) !== 'off';
    }
}
