<?php

declare(strict_types=1);

namespace App\Job;

final class EnqueueResult
{
    private function __construct(public readonly ?int $runId, public readonly string $message)
    {
    }

    public static function queued(int $runId): self
    {
        return new self($runId, 'Prüfung eingereiht.');
    }

    public static function rejected(string $message): self
    {
        return new self(null, $message);
    }

    public function ok(): bool
    {
        return $this->runId !== null;
    }
}
