<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;

/** Read-only OSM API helper (changeset batch + optional object history). */
final class OsmApiReader
{
    public function __construct(
        private readonly PoliteHttp $http,
        private readonly string $baseUrl,
        private readonly string $referer,
    ) {
    }

    /**
     * @param list<int> $ids
     * @return array<int,array{user:?string,comment:?string,created_at:?string}>
     * @throws BudgetExceeded
     * @throws CircuitOpen
     * @throws LimitReached
     * @throws NetworkException
     */
    public function changesets(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $chunks = array_chunk($ids, 100);
        $out = [];
        foreach ($chunks as $chunk) {
            $url = rtrim($this->baseUrl, '/') . '/api/0.6/changesets?changesets=' . implode(',', $chunk);
            $response = $this->http->request(
                NetPolicy::OSM_API,
                'osm_api',
                'GET',
                $url,
                ['Referer' => $this->referer],
                null,
                15,
            );
            if ($response->status !== 200) {
                throw new NetworkException('OSM API HTTP ' . $response->status);
            }
            $data = json_decode($response->body, true);
            $items = is_array($data) ? ($data['changesets'] ?? []) : [];
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $cs) {
                if (!is_array($cs)) {
                    continue;
                }
                $id = (int) ($cs['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $tags = is_array($cs['tags'] ?? null) ? $cs['tags'] : [];
                $out[$id] = [
                    'user' => isset($cs['user']) && is_scalar($cs['user']) ? (string) $cs['user'] : null,
                    'comment' => isset($tags['comment']) && is_scalar($tags['comment']) ? (string) $tags['comment'] : null,
                    'created_at' => isset($cs['created_at']) && is_scalar($cs['created_at']) ? (string) $cs['created_at'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * @return list<array{version:int,changeset:int,tags:array<string,string>,timestamp:?string}>
     * @throws BudgetExceeded
     * @throws CircuitOpen
     * @throws LimitReached
     * @throws NetworkException
     */
    public function objectHistory(string $type, int $id): array
    {
        if (!in_array($type, ['node', 'way', 'relation'], true) || $id <= 0) {
            return [];
        }
        $url = rtrim($this->baseUrl, '/') . '/api/0.6/' . $type . '/' . $id . '/history';
        $response = $this->http->request(
            NetPolicy::OSM_API,
            'osm_api',
            'GET',
            $url,
            ['Referer' => $this->referer],
            null,
            15,
        );
        if ($response->status !== 200) {
            throw new NetworkException('OSM API HTTP ' . $response->status);
        }

        return self::parseHistoryXml($response->body, $type);
    }

    /**
     * @return list<array{version:int,changeset:int,tags:array<string,string>,timestamp:?string}>
     */
    private static function parseHistoryXml(string $xml, string $type): array
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            return [];
        }
        $reader = new \XMLReader();
        if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            return [];
        }
        $out = [];
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== $type) {
                    continue;
                }
                $version = (int) $reader->getAttribute('version');
                $changeset = (int) $reader->getAttribute('changeset');
                $timestamp = $reader->getAttribute('timestamp') ?: null;
                $node = $reader->expand();
                $tags = [];
                if ($node instanceof \DOMNode) {
                    foreach ($node->childNodes as $child) {
                        if ($child instanceof \DOMElement && $child->localName === 'tag') {
                            $k = $child->getAttribute('k');
                            if ($k !== '') {
                                $tags[$k] = $child->getAttribute('v');
                            }
                        }
                    }
                }
                $out[] = [
                    'version' => $version,
                    'changeset' => $changeset,
                    'tags' => $tags,
                    'timestamp' => $timestamp,
                ];
            }
        } finally {
            $reader->close();
        }

        return $out;
    }
}