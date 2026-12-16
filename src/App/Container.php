<?php

declare(strict_types=1);

namespace App\App;

use Closure;
use RuntimeException;

/**
 * Minimal service container: ids are class names, services are created lazily and cached.
 */
final class Container
{
    /** @var array<string,Closure(self): object> */
    private array $factories = [];

    /** @var array<string,object> */
    private array $instances = [];

    /**
     * Register (or replace) a factory.
     *
     * @param Closure(self): object $factory
     */
    public function set(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (!isset($this->instances[$id])) {
            if (!isset($this->factories[$id])) {
                throw new RuntimeException('Service not registered: ' . $id);
            }
            $this->instances[$id] = ($this->factories[$id])($this);
        }
        $instance = $this->instances[$id];
        if (!$instance instanceof $id) {
            throw new RuntimeException('Service factory returned the wrong type for ' . $id);
        }

        return $instance;
    }
}
