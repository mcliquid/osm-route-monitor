<?php

declare(strict_types=1);

namespace App\App;

final class RouteMatch
{
    /**
     * @param array<string,string> $params
     * @param list<string> $allowedMethods
     */
    private function __construct(
        public readonly ?Route $route,
        public readonly array $params,
        public readonly array $allowedMethods,
    ) {
    }

    /** @param array<string,string> $params */
    public static function found(Route $route, array $params): self
    {
        return new self($route, $params, [$route->method]);
    }

    public static function notFound(): self
    {
        return new self(null, [], []);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(null, [], $allowed);
    }

    public function isFound(): bool
    {
        return $this->route !== null;
    }

    public function isMethodNotAllowed(): bool
    {
        return $this->route === null && $this->allowedMethods !== [];
    }
}
