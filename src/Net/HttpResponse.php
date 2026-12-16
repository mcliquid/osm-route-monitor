<?php

declare(strict_types=1);

namespace App\Net;

final class HttpResponse
{
    /** @param array<string,string> $headers lower-case header names; for repeated headers the last value wins */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bytes(): int
    {
        return strlen($this->body);
    }
}
