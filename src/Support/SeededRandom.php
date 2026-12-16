<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Deterministic generator for tests. NOT cryptographically secure; never use in production wiring.
 */
final class SeededRandom implements Random
{
    private int $counter = 0;

    public function __construct(private readonly int $seed = 1)
    {
    }

    public function bytes(int $length): string
    {
        $out = '';
        while (strlen($out) < $length) {
            $out .= hash('sha256', $this->seed . ':' . $this->counter++, true);
        }

        return substr($out, 0, $length);
    }

    public function int(int $min, int $max): int
    {
        if ($min > $max) {
            throw new \InvalidArgumentException('min must not exceed max');
        }
        $value = unpack('J', $this->bytes(8));
        $raw = is_array($value) ? (int) $value[1] : 0;

        return $min + (int) (abs($raw % ($max - $min + 1)));
    }
}
