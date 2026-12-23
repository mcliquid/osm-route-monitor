<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use App\Support\Time;
use DateTimeImmutable;

final class ProviderStateRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $provider): ProviderState
    {
        $row = $this->db->fetchOne('SELECT * FROM provider_state WHERE provider = ?', [$provider]);
        if ($row === null) {
            return new ProviderState($provider);
        }

        return new ProviderState(
            $provider,
            (int) $row['consecutive_failures'],
            self::time($row['backoff_until']),
            self::time($row['circuit_open_until']),
            self::time($row['last_request_at']),
            isset($row['last_request_subsec']) ? (int) $row['last_request_subsec'] : 0,
            is_string($row['last_error']) ? $row['last_error'] : null,
        );
    }

    /** @return list<ProviderState> */
    public function all(): array
    {
        $states = [];
        foreach ($this->db->fetchAll('SELECT provider FROM provider_state ORDER BY provider') as $row) {
            $states[] = $this->get((string) $row['provider']);
        }

        return $states;
    }

    public function touch(string $provider, DateTimeImmutable $now): void
    {
        $subsec = (int) $now->format('u');
        $this->db->execute(
            'INSERT INTO provider_state (provider, last_request_at, last_request_subsec) VALUES (?, ?, ?)
             ON CONFLICT(provider) DO UPDATE SET
                last_request_at = excluded.last_request_at,
                last_request_subsec = excluded.last_request_subsec',
            [$provider, Time::iso($now), $subsec],
        );
    }

    public function recordSuccess(string $provider): void
    {
        $this->db->execute(
            'INSERT INTO provider_state (provider, consecutive_failures) VALUES (?, 0)
             ON CONFLICT(provider) DO UPDATE SET
                consecutive_failures = 0, backoff_until = NULL, circuit_open_until = NULL, last_error = NULL',
            [$provider],
        );
    }

    public function recordFailure(
        string $provider,
        int $failures,
        ?DateTimeImmutable $backoffUntil,
        ?DateTimeImmutable $circuitOpenUntil,
        string $error,
    ): void {
        $this->db->execute(
            'INSERT INTO provider_state (provider, consecutive_failures, backoff_until, circuit_open_until, last_error)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(provider) DO UPDATE SET
                consecutive_failures = excluded.consecutive_failures,
                backoff_until = excluded.backoff_until,
                circuit_open_until = excluded.circuit_open_until,
                last_error = excluded.last_error',
            [
                $provider,
                $failures,
                $backoffUntil === null ? null : Time::iso($backoffUntil),
                $circuitOpenUntil === null ? null : Time::iso($circuitOpenUntil),
                mb_substr($error, 0, 500),
            ],
        );
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        return is_string($value) && $value !== '' ? Time::parse($value) : null;
    }
}
