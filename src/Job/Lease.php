<?php

declare(strict_types=1);

namespace App\Job;

use App\Repository\LockRepository;
use App\Support\Clock;
use App\Support\Random;
use App\Support\Time;

/**
 * The single worker lease (SPECIFICATION section 9): only one slice works at a time.
 */
final class Lease
{
    public const NAME = 'worker';

    private ?string $owner = null;

    public function __construct(
        private readonly LockRepository $locks,
        private readonly Clock $clock,
        private readonly Random $random,
        private readonly int $ttlS,
    ) {
    }

    public function acquire(): bool
    {
        $owner = bin2hex($this->random->bytes(8));
        $now = $this->clock->now();
        if (!$this->locks->tryAcquire(self::NAME, $owner, Time::iso($now), Time::iso($now->modify('+' . $this->ttlS . ' seconds')))) {
            return false;
        }
        $this->owner = $owner;

        return true;
    }

    /** False if the lease was lost (expired and taken over): the caller must stop working. */
    public function renew(): bool
    {
        if ($this->owner === null) {
            return false;
        }

        return $this->locks->renew(self::NAME, $this->owner, Time::iso($this->clock->now()->modify('+' . $this->ttlS . ' seconds')));
    }

    public function release(): void
    {
        if ($this->owner !== null) {
            $this->locks->release(self::NAME, $this->owner);
            $this->owner = null;
        }
    }

    public function held(): bool
    {
        return $this->owner !== null;
    }

    /** True only when this process still owns the worker lease (AUDIT-009). */
    public function stillOwned(): bool
    {
        return $this->owner !== null && $this->renew();
    }
}
