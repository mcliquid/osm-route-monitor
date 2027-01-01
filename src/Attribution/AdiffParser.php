<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\LatLon;
use App\Support\ValidationException;
use XMLReader;

/**
 * Streaming Overpass augmented-diff parser (SPECIFICATION section 11.3).
 * Uses XMLReader with LIBXML_NONET, rejects DOCTYPE, expands each action element.
 */
final class AdiffParser
{
    /**
     * @return \Generator<int,OsmChange>
     */
    public static function each(string $xml): \Generator
    {
        if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
            throw new ValidationException('Overpass-Antwort enthält ein DOCTYPE und wird abgelehnt.');
        }
        $reader = new XMLReader();
        if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ValidationException('Overpass-Antwort ist kein gültiges XML.');
        }
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'action') {
                    continue;
                }
                $type = (string) $reader->getAttribute('type');
                $node = $reader->expand();
                if (!$node instanceof \DOMNode) {
                    continue;
                }
                $change = self::fromAction($type, $node);
                if ($change !== null) {
                    yield $change;
                }
            }
        } finally {
            $reader->close();
        }
    }

    /** @return list<OsmChange> */
    public static function parse(string $xml): array
    {
        return iterator_to_array(self::each($xml), false);
    }

    private static function fromAction(string $action, \DOMNode $node): ?OsmChange
    {
        $old = null;
        $new = null;
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            if ($child->localName === 'old') {
                $old = self::firstObject($child);
            } elseif ($child->localName === 'new') {
                $new = self::firstObject($child);
            } elseif (in_array($child->localName, ['node', 'way', 'relation'], true)) {
                $new = self::readObject($child);
            }
        }
        if ($action === 'create' && $new === null && $old === null) {
            return null;
        }
        $primary = $new ?? $old;
        if ($primary === null) {
            return null;
        }
        $secondary = $new !== null ? $old : null;

        $visible = true;
        if ($action === 'delete') {
            if ($new !== null && array_key_exists('visible', $new)) {
                $visible = (bool) $new['visible'];
            } elseif ($old !== null && array_key_exists('visible', $old)) {
                $visible = (bool) $old['visible'];
            }
        }

        return new OsmChange(
            $primary['type'],
            $primary['id'],
            $action,
            $action === 'create' ? null : ($secondary['version'] ?? $old['version'] ?? null),
            $action === 'delete' ? null : ($primary['version'] ?? null),
            $primary['changeset'] ?? ($old['changeset'] ?? null),
            $primary['user'] ?? ($old['user'] ?? null),
            $primary['timestamp'] ?? ($old['timestamp'] ?? null),
            $old['tags'] ?? [],
            $new['tags'] ?? [],
            $old['geometry'] ?? [],
            $new['geometry'] ?? [],
            $new['members'] ?? $old['members'] ?? [],
            $visible,
            $old['nd_ids'] ?? [],
            $new['nd_ids'] ?? [],
        );
    }

    /** @return array{type:string,id:int,version:?int,changeset:?int,user:?string,timestamp:?string,tags:array<string,string>,geometry:list<LatLon>,members:list<array{type:string,id:int,role:string}>,visible:bool,nd_ids:list<int>}|null */
    private static function firstObject(\DOMElement $parent): ?array
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && in_array($child->localName, ['node', 'way', 'relation'], true)) {
                return self::readObject($child);
            }
        }

        return null;
    }

    /** @return array{type:string,id:int,version:?int,changeset:?int,user:?string,timestamp:?string,tags:array<string,string>,geometry:list<LatLon>,members:list<array{type:string,id:int,role:string}>,visible:bool,nd_ids:list<int>} */
    private static function readObject(\DOMElement $el): array
    {
        $tags = [];
        $geometry = [];
        $ndIds = [];
        foreach ($el->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            if ($child->localName === 'tag') {
                $key = $child->getAttribute('k');
                if ($key !== '') {
                    $tags[$key] = $child->getAttribute('v');
                }
            } elseif ($child->localName === 'nd') {
                $ref = $child->getAttribute('ref');
                if ($ref !== '' && ctype_digit($ref)) {
                    $ndIds[] = (int) $ref;
                }
                $lat = $child->getAttribute('lat');
                $lon = $child->getAttribute('lon');
                if ($lat !== '' && $lon !== '') {
                    $geometry[] = new LatLon((float) $lat, (float) $lon);
                }
            }
        }
        if ($el->localName === 'node') {
            $lat = $el->getAttribute('lat');
            $lon = $el->getAttribute('lon');
            if ($lat !== '' && $lon !== '') {
                $geometry = [new LatLon((float) $lat, (float) $lon)];
            }
        }

        $members = [];
        if ($el->localName === 'relation') {
            foreach ($el->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->localName === 'member') {
                    $type = $child->getAttribute('type');
                    $ref = (int) $child->getAttribute('ref');
                    if ($type !== '' && $ref > 0) {
                        $members[] = ['type' => $type, 'id' => $ref, 'role' => $child->getAttribute('role')];
                    }
                }
            }
        }

        return [
            'type' => $el->localName,
            'id' => (int) $el->getAttribute('id'),
            'version' => $el->hasAttribute('version') ? (int) $el->getAttribute('version') : null,
            'changeset' => $el->hasAttribute('changeset') ? (int) $el->getAttribute('changeset') : null,
            'user' => $el->hasAttribute('user') ? $el->getAttribute('user') : null,
            'timestamp' => $el->hasAttribute('timestamp') ? $el->getAttribute('timestamp') : null,
            'visible' => !$el->hasAttribute('visible') || $el->getAttribute('visible') !== 'false',
            'tags' => $tags,
            'geometry' => $geometry,
            'members' => $members,
            'nd_ids' => $ndIds,
        ];
    }

    public static function isUsableAdiff(string $body): bool
    {
        if (preg_match('/<!DOCTYPE/i', $body) === 1) {
            return false;
        }
        if (preg_match('/<remark\b/i', $body) === 1) {
            return false;
        }

        return str_contains($body, '<action');
    }
}