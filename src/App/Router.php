<?php

declare(strict_types=1);

namespace App\App;

use Closure;
use InvalidArgumentException;

/**
 * Exact-match router with {name} placeholders ({id} matches digits only, others any non-slash text).
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @param array{class-string, string}|Closure $handler */
    public function get(string $pattern, array|Closure $handler, bool $public = false): void
    {
        $this->add('GET', $pattern, $handler, $public);
    }

    /** @param array{class-string, string}|Closure $handler */
    public function post(string $pattern, array|Closure $handler, bool $public = false): void
    {
        $this->add('POST', $pattern, $handler, $public);
    }

    /** @param array{class-string, string}|Closure $handler */
    public function add(string $method, string $pattern, array|Closure $handler, bool $public = false): void
    {
        $this->routes[] = new Route($method, $pattern, $handler, $public, self::compile($pattern));
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function match(string $method, string $path): RouteMatch
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route->regex, $path, $matches) !== 1) {
                continue;
            }
            if ($route->method !== $method) {
                $allowed[] = $route->method;
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }

            return RouteMatch::found($route, $params);
        }

        return $allowed === [] ? RouteMatch::notFound() : RouteMatch::methodNotAllowed(array_values(array_unique($allowed)));
    }

    private static function compile(string $pattern): string
    {
        if ($pattern === '' || $pattern[0] !== '/') {
            throw new InvalidArgumentException('Route pattern must start with "/": ' . $pattern);
        }
        $parts = preg_split('/(\{[a-z_]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            throw new InvalidArgumentException('Invalid route pattern: ' . $pattern);
        }

        $regex = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{([a-z_]+)\}$/', $part, $m) === 1) {
                $regex .= '(?P<' . $m[1] . '>' . ($m[1] === 'id' ? '\d+' : '[^/]+') . ')';
            } else {
                $regex .= preg_quote($part, '#');
            }
        }

        return '#^' . $regex . '$#';
    }
}
