<?php

declare(strict_types=1);

namespace App\App;

use Closure;

final class Route
{
    /**
     * @param array{class-string, string}|Closure $handler controller class and method, or a closure (Request, params): Response
     * @param bool $public true = reachable without login (login page only)
     */
    public function __construct(
        public readonly string $method,
        public readonly string $pattern,
        public readonly array|Closure $handler,
        public readonly bool $public,
        public readonly string $regex,
    ) {
    }

    /** True for methods that change state and therefore require CSRF protection. */
    public function isStateChanging(): bool
    {
        return $this->method !== 'GET';
    }
}
