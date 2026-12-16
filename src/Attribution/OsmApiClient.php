<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Repository\ChangesetRecord;
use App\Repository\ChangesetRepository;
use App\Support\Clock;
use App\Support\Time;

/**
 * Read-only OSM API client for changeset metadata (SPECIFICATION section 11.4).
 * Never creates or uploads anything (AGENTS.md: no write access to OSM).
 */
final class OsmApiClient
{
    public function __construct(
        private readonly PoliteHttp $http,
        private readonly ChangesetRepository $changesets,
        private readonly Clock $clock,
        private readonly string $baseUrl,
        private readonly bool $enabled,
    ) {
    }

    /**
     * @return ChangesetRecord|null null if disabled, not found or temporarily unavailable
     * @throws BudgetExceeded
     * @throws LimitReached
     * @throws CircuitOpen
     * @throws NetworkException
     */
    public function changeset(int $id): ?ChangesetRecord
    {
        $cached = $this->changesets->find($id);
        if ($cached !== null && $cached->closedAt !== null) {
            return $cached;
        }
        if (!$this->enabled) {
            return $cached;
        }

        $response = $this->http->request(
            NetPolicy::OSM_API,
            NetPolicy::OSM_API,
            'GET',
            rtrim($this->baseUrl, '/') . '/api/0.6/changeset/' . $id . '.json',
            [],
            null,
            30,
        );
        if ($response->status === 404) {
            return $cached;
        }
        if ($response->status !== 200) {
            throw new NetworkException('OSM API HTTP ' . $response->status);
        }
        $data = json_decode($response->body, true);
        $cs = is_array($data) ? ($data['changeset'] ?? null) : null;
        if (!is_array($cs)) {
            throw new NetworkException('OSM API: invalid changeset JSON');
        }
        $tags = is_array($cs['tags'] ?? null) ? $cs['tags'] : [];
        $record = new ChangesetRecord(
            $id,
            isset($cs['user']) && is_scalar($cs['user']) ? (string) $cs['user'] : null,
            self::iso($cs['created_at'] ?? null),
            self::iso($cs['closed_at'] ?? null),
            isset($tags['comment']) && is_scalar($tags['comment']) ? (string) $tags['comment'] : null,
            isset($tags['source']) && is_scalar($tags['source']) ? (string) $tags['source'] : null,
            isset($tags['created_by']) && is_scalar($tags['created_by']) ? (string) $tags['created_by'] : null,
            Time::iso($this->clock->now()),
        );
        $this->changesets->save($record);

        return $record;
    }

    private static function iso(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Time::iso(new \DateTimeImmutable($value));
        } catch (\Throwable) {
            return null;
        }
    }
}
