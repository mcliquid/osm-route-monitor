<?php

declare(strict_types=1);

namespace App\Ops;

/**
 * Exclusive worker lock for one cron/UI slice (SCOPE_RESET section 4.1).
 *
 * Held from acquire until release for the entire slice (including HTTP and mail).
 * Uses flock on data/worker.lock; the kernel releases the lock when the process ends.
 */
final class WorkerLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $path)
    {
    }

    public function tryAcquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }
        $fp = fopen($this->path, 'c+b');
        if ($fp === false) {
            return false;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);

            return false;
        }
        $this->handle = $fp;

        return true;
    }

    public function held(): bool
    {
        return $this->handle !== null;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}