<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;
use App\Support\Time;
use DateTimeImmutable;

final class ProviderStateRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly MetaRepository $meta,
    ) {
    }

    public function get(string $provider): ProviderState
    {
        $raw = $this->meta->get($this->key($provider));
        if ($raw === null || $raw === '') {
            return new ProviderState($provider);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return new ProviderState($provider);
        }

        return new ProviderState(
            $provider,
            (int) ($data['consecutive_failures'] ?? 0),
            self::time($data['backoff_until'] ?? null),
            self::time($data['circuit_open_until'] ?? null),
            self::time($data['last_request_at'] ?? null),
            (int) ($data['last_request_subsec'] ?? 0),
            self::time($data['last_request_finished_at'] ?? null),
            (int) ($data['last_request_finished_subsec'] ?? 0),
            (bool) ($data['manual_block'] ?? false),
            is_string($data['last_error'] ?? null) ? $data['last_error'] : null,
        );
    }

    /** @return list<ProviderState> */
    public function all(): array
    {
        $states = [];
        foreach ($this->db->fetchAll("SELECT key FROM meta WHERE key LIKE 'provider.%' ORDER BY key") as $row) {
            $key = (string) $row['key'];
            $provider = substr($key, strlen('provider.'));
            if ($provider !== '') {
                $states[] = $this->get($provider);
            }
        }

        return $states;
    }

    public function touch(string $provider, DateTimeImmutable $now): void
    {
        $state = $this->get($provider);
        $data = $this->encode($state);
        $data['last_request_at'] = Time::iso($now);
        $data['last_request_subsec'] = (int) $now->format('u');
        $this->meta->set($this->key($provider), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function touchFinished(string $provider, DateTimeImmutable $now): void
    {
        $state = $this->get($provider);
        $data = $this->encode($state);
        $data['last_request_finished_at'] = Time::iso($now);
        $data['last_request_finished_subsec'] = (int) $now->format('u');
        $this->meta->set($this->key($provider), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function recordSuccess(string $provider): void
    {
        $data = $this->encode($this->get($provider));
        $data['consecutive_failures'] = 0;
        $data['backoff_until'] = null;
        $data['circuit_open_until'] = null;
        $data['manual_block'] = false;
        $data['last_error'] = null;
        $this->meta->set($this->key($provider), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function recordManualBlock(string $provider, string $error): void
    {
        $data = $this->encode($this->get($provider));
        $data['manual_block'] = true;
        $data['consecutive_failures'] = max((int) ($data['consecutive_failures'] ?? 0), 1);
        $data['last_error'] = mb_substr($error, 0, 500);
        $this->meta->set($this->key($provider), json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function recordFailure(
        string $provider,
        int $failures,
        ?DateTimeImmutable $backoffUntil,
        ?DateTimeImmutable $circuitOpenUntil,
        string $error,
    ): void {
        $data = $this->encode($this->get($provider));
        $data['consecutive_failures'] = $failures;
        $data['backoff_until'] = $backoffUntil === null ? null : Time::iso($backoffUntil);
        $data['circuit_open_until'] = $circuitOpenUntil === null ? null : Time::iso($circuitOpenUntil);
        $data['last_error'] = mb_substr($error, 0, 500);
        $this->meta->set($this->key($provider), json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function key(string $provider): string
    {
        return 'provider.' . $provider;
    }

    /** @return array<string,mixed> */
    private function encode(ProviderState $state): array
    {
        return [
            'consecutive_failures' => $state->consecutiveFailures,
            'backoff_until' => $state->backoffUntil === null ? null : Time::iso($state->backoffUntil),
            'circuit_open_until' => $state->circuitOpenUntil === null ? null : Time::iso($state->circuitOpenUntil),
            'last_request_at' => $state->lastRequestAt === null ? null : Time::iso($state->lastRequestAt),
            'last_request_subsec' => $state->lastRequestSubsec,
            'last_request_finished_at' => $state->lastRequestFinishedAt === null ? null : Time::iso($state->lastRequestFinishedAt),
            'last_request_finished_subsec' => $state->lastRequestFinishedSubsec,
            'manual_block' => $state->manualBlock,
            'last_error' => $state->lastError,
        ];
    }

    private static function time(mixed $iso): ?DateTimeImmutable
    {
        if (!is_string($iso) || $iso === '') {
            return null;
        }

        return Time::parse($iso);
    }
}