<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\LatLon;
use App\Geo\Polyline;
use App\Geo\Projection;
use App\Geo\SegmentIndex;
use App\Geo\Track;
use App\Repository\FindingRecord;
use App\Repository\ReferenceRecord;
use App\Repository\ReferenceRepository;
use App\Repository\RunRecord;
use App\Repository\RunRepository;
use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetworkException;
use App\Support\ValidationException;

/**
 * Turns an Overpass adiff into ranked cause items; performs at most $maxHistoryFetches OSM history calls
 * and one batched changeset call via OsmApiReader.
 */
final class CauseAnalyzer
{
    private const BROUTER_LAG_DAYS = 9;
    private const CORRIDOR_M = 25.0;

    public function __construct(
        private readonly RunRepository $runs,
        private readonly ReferenceRepository $references,
        private readonly int $maxHistoryFetches = 3,
        private readonly int $maxItems = 20,
    ) {
    }

    /**
     * @return array{t1:string,t2:string,conservative:bool,notes:list<string>}
     */
    public function timeWindow(FindingRecord $finding): array
    {
        $notes = [];
        $discover = $this->runs->find($finding->firstRunId);
        if ($discover === null) {
            throw new ValidationException('Prüflauf der Meldung nicht gefunden.');
        }
        $t2 = $discover->startedAt;
        $prior = null;
        foreach ($this->runs->completedChecks($finding->routeId, $finding->referenceId, $finding->firstRunId, 30) as $run) {
            if (self::isSuitablePriorRun($run)) {
                $prior = $run;
                break;
            }
        }
        $conservative = false;
        if ($prior === null) {
            $reference = $this->references->find($finding->referenceId);
            if ($reference === null || $reference->createdRunId === null) {
                throw new ValidationException('Referenz oder Referenzlauf fehlt für das Zeitfenster.');
            }
            $refRun = $this->runs->find($reference->createdRunId);
            if ($refRun === null) {
                throw new ValidationException('Referenzlauf nicht gefunden.');
            }
            $anchor = $refRun->startedAt;
            $conservative = true;
            $notes[] = 'Es gab keinen erfolgreichen Prüflauf vor der Entdeckung; als Start dient die Referenz (konservativer Fallback).';
        } else {
            $anchor = $prior->startedAt;
        }
        $t1 = (new \DateTimeImmutable($anchor))
            ->modify('-' . self::BROUTER_LAG_DAYS . ' days')
            ->format('Y-m-d\TH:i:s\Z');
        $notes[] = 'Der unbekannte BRouter-Kartenstand kann Ursachen kurz vor Ende des Fensters noch ausblenden.';

        return ['t1' => $t1, 't2' => $t2, 'conservative' => $conservative, 'notes' => $notes];
    }

    /**
     * @param callable(string):string $fetchOverpass must perform exactly one Overpass request
     * @return array<string,mixed>
     */
    public function investigate(
        FindingRecord $finding,
        ?ReferenceRecord $reference,
        ?RunRecord $discoverRun,
        callable $fetchOverpass,
        OsmApiReader $osm,
        ?string $refEngine,
        ?string $discoverEngine,
    ): array {
        $window = $this->timeWindow($finding);
        $built = OverpassCauseQuery::build($finding->refGeometry, $finding->curGeometry, $window['t1'], $window['t2']);
        if (isset($built['error'])) {
            return $this->payload($finding, $window, CauseResult::STATUS_ERROR, [], 0, $built['error'], $window['notes']);
        }

        $xml = $fetchOverpass($built['query']);
        AdiffParser::assertValidEnvelope($xml);

        $changes = AdiffParser::parse($xml);
        /** @var array<int,OsmChange> $nodeMods */
        $nodeMods = [];
        foreach ($changes as $change) {
            if ($change->type === 'node' && $change->action === 'modify') {
                $nodeMods[$change->id] = $change;
            }
        }

        $context = self::lineContext($finding->refGeometry, $finding->curGeometry);
        $historyBudget = $this->maxHistoryFetches;
        $osmCalls = 0;
        $items = [];
        $unlikely = 0;
        $changesetIds = [];

        foreach ($changes as $change) {
            $diff = CauseTagDiff::diff($change->oldTags, $change->newTags);
            $geomChanged = self::geometryChanged($change);
            if ($change->action === 'delete' && $change->visible) {
                continue;
            }
            if (CauseTagDiff::isEmpty($diff) && !$geomChanged && $change->action !== 'create' && $change->action !== 'delete') {
                continue;
            }
            $tier = CauseRelevance::tier($change, $diff, $geomChanged);
            if ($tier === CauseRelevance::UNLIKELY) {
                $unlikely++;
                continue;
            }
            $isRestriction = $change->type === 'relation'
                && (($change->newTags['type'] ?? $change->oldTags['type'] ?? '') === 'restriction');
            $line = self::lineSide($change, $context);
            if ($line === null && !$isRestriction) {
                continue;
            }
            if ($line === null) {
                $line = 'unknown';
            }

            [$changesetId, $unclear] = self::attributedChangeset($change, $nodeMods, $geomChanged);
            if ($change->oldVersion !== null && $change->newVersion !== null && $change->newVersion - $change->oldVersion > 1) {
                if ($historyBudget <= 0 || $osmCalls >= 4) {
                    $changesetId = null;
                    $unclear = true;
                    $window['notes'][] = 'Objekthistorie-Limit erreicht; Changeset-Zuordnung teils unklar.';
                } else {
                    try {
                        $history = $osm->objectHistory($change->type, $change->id);
                        $osmCalls++;
                        $historyBudget--;
                        $tagged = self::tagChangesFromHistory($history, $change->oldVersion, $change->newVersion, $diff);
                        $diff = $tagged['diff'];
                        if ($tagged['unclear']) {
                            $changesetId = null;
                            $unclear = true;
                        } else {
                            $changesetId = $tagged['changeset'];
                            $unclear = false;
                        }
                    } catch (BudgetExceeded | CircuitOpen | LimitReached | NetworkException) {
                        $changesetId = null;
                        $unclear = true;
                        $window['notes'][] = 'Objekthistorie nicht verfügbar; Changeset-Zuordnung unklar.';
                    }
                }
            }

            if ($changesetId !== null) {
                $changesetIds[$changesetId] = true;
            }

            $items[] = [
                'tier' => $tier,
                'type' => $change->type,
                'id' => $change->id,
                'action' => self::displayAction($change),
                'line' => $line,
                'tag_changes' => self::formatTagChanges($diff),
                'geometry' => self::geometryLabel($change, $geomChanged),
                'changeset_id' => $changesetId,
                'changeset_unclear' => $unclear,
                'rule' => self::ruleText($change, $diff, $geomChanged, $line, $isRestriction),
                'old_geometry' => $change->encodedOldGeometry(),
                'new_geometry' => $change->encodedNewGeometry(),
            ];
            if (count($items) >= $this->maxItems) {
                break;
            }
        }

        usort($items, static function (array $a, array $b): int {
            $order = [CauseRelevance::LIKELY => 0, CauseRelevance::POSSIBLE => 1, CauseRelevance::UNLIKELY => 2];
            $ta = $order[$a['tier']] ?? 9;
            $tb = $order[$b['tier']] ?? 9;
            if ($ta !== $tb) {
                return $ta <=> $tb;
            }

            return ($b['changeset_id'] ?? 0) <=> ($a['changeset_id'] ?? 0);
        });

        $meta = [];
        if ($osmCalls < 4 && $changesetIds !== []) {
            try {
                $meta = $osm->changesets(array_map('intval', array_keys($changesetIds)));
                $osmCalls++;
            } catch (BudgetExceeded | CircuitOpen | LimitReached | NetworkException) {
                $window['notes'][] = 'Changeset-Metadaten nicht verfügbar; bekannte Changeset-IDs bleiben sichtbar.';
            }
        }
        foreach ($items as &$item) {
            $cs = $item['changeset_id'];
            if ($cs !== null && isset($meta[$cs])) {
                $item['user'] = $meta[$cs]['user'];
                $item['comment'] = $meta[$cs]['comment'];
                $item['timestamp'] = $meta[$cs]['created_at'];
            }
        }
        unset($item);

        $status = $items === [] ? CauseResult::STATUS_EMPTY : CauseResult::STATUS_OK;
        if ($refEngine !== null && $discoverEngine !== null && $refEngine !== $discoverEngine) {
            $window['notes'][] = sprintf(
                'BRouter wurde zwischen Referenz und Entdeckung aktualisiert (%s → %s). Die Abweichung kann allein daher kommen.',
                $refEngine,
                $discoverEngine,
            );
        }

        return $this->payload($finding, $window, $status, $items, $unlikely, null, $window['notes']);
    }

    /**
     * @param array{t1:string,t2:string,conservative:bool,notes:list<string>} $window
     * @param list<string> $notes
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function payload(
        FindingRecord $finding,
        array $window,
        string $status,
        array $items,
        int $unlikely,
        ?string $error,
        array $notes,
    ): array {
        return [
            'fingerprint' => $finding->fingerprint,
            'scope_key' => CauseResult::scopeKey($finding, $window['t1'], $window['t2']),
            'status' => $status,
            'analyzed_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            't1' => $window['t1'],
            't2' => $window['t2'],
            't1_conservative' => $window['conservative'],
            'notes' => $notes,
            'items' => $items,
            'unlikely_count' => $unlikely,
            'error' => $error,
        ];
    }

    /**
     * @param array<int,OsmChange> $nodeMods
     * @return array{0:?int,1:bool}
     */
    private static function attributedChangeset(OsmChange $change, array $nodeMods, bool $geomChanged): array
    {
        if ($change->type === 'way' && $change->action === 'modify'
            && $change->oldVersion !== null && $change->newVersion !== null
            && $change->oldVersion === $change->newVersion && $geomChanged) {
            $moved = [];
            foreach ($change->newNdIds as $nid) {
                if (!isset($nodeMods[$nid]) || !self::geometryChanged($nodeMods[$nid])) {
                    continue;
                }
                if ($nodeMods[$nid]->changeset !== null) {
                    $moved[$nodeMods[$nid]->changeset] = true;
                }
            }
            if (count($moved) === 1) {
                return [(int) array_key_first($moved), false];
            }

            return [null, true];
        }
        if ($change->type === 'node' && $change->action === 'modify') {
            return [$change->changeset, false];
        }

        return [$change->changeset, false];
    }

    private static function isSuitablePriorRun(RunRecord $run): bool
    {
        if (($run->summary['partial'] ?? false) === true) {
            return false;
        }
        if (($run->summary['coverage_complete'] ?? true) === false) {
            return false;
        }
        if ($run->outcome === 'partial') {
            return false;
        }

        return true;
    }

    /**
     * @param list<array{version:int,changeset:int,tags:array<string,string>,timestamp:?string}> $history
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     * @return array{diff:array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>},changeset:?int,unclear:bool}
     */
    private static function tagChangesFromHistory(array $history, int $fromV, int $toV, array $diff): array
    {
        $byVersion = [];
        foreach ($history as $row) {
            $byVersion[$row['version']] = $row;
        }
        if (!isset($byVersion[$fromV], $byVersion[$toV])) {
            return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
        }
        $rebuilt = CauseTagDiff::diff($byVersion[$fromV]['tags'], $byVersion[$toV]['tags']);
        if (CauseTagDiff::isEmpty($rebuilt)) {
            return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
        }
        $diff = $rebuilt;
        $changesets = [];
        foreach (self::tagKeys($rebuilt) as $key) {
            $before = $byVersion[$fromV]['tags'][$key] ?? null;
            if (isset($rebuilt['removed'][$key])) {
                $after = null;
            } elseif (isset($rebuilt['added'][$key])) {
                $after = $rebuilt['added'][$key];
            } elseif (isset($rebuilt['changed'][$key])) {
                $after = $rebuilt['changed'][$key][1];
            } else {
                return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
            }
            $found = null;
            for ($v = $fromV + 1; $v <= $toV; $v++) {
                if (!isset($byVersion[$v], $byVersion[$v - 1])) {
                    return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
                }
                $prev = $byVersion[$v - 1]['tags'][$key] ?? null;
                $cur = $byVersion[$v]['tags'][$key] ?? null;
                if ($prev === $before && $cur === $after) {
                    $found = $byVersion[$v]['changeset'] ?? null;
                    break;
                }
            }
            if ($found === null) {
                return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
            }
            $changesets[$found] = true;
        }
        if (count($changesets) !== 1) {
            return ['diff' => $diff, 'changeset' => null, 'unclear' => true];
        }

        return ['diff' => $diff, 'changeset' => (int) array_key_first($changesets), 'unclear' => false];
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     * @return list<string>
     */
    private static function tagKeys(array $diff): array
    {
        return array_values(array_unique([
            ...array_keys($diff['changed']),
            ...array_keys($diff['added']),
            ...array_keys($diff['removed']),
        ]));
    }

    /**
     * @return array{projection:Projection,refIndex:?SegmentIndex,curIndex:?SegmentIndex}|null
     */
    private static function lineContext(string $refEncoded, string $curEncoded): ?array
    {
        $ref = Polyline::decode($refEncoded);
        $cur = Polyline::decode($curEncoded);
        if ($ref === [] && $cur === []) {
            return null;
        }
        $anchor = $ref !== [] ? $ref[0] : $cur[0];
        $projection = new Projection($anchor);
        $refIndex = $ref === [] ? null : new SegmentIndex($projection->toXyAll($ref));
        $curIndex = $cur === [] ? null : new SegmentIndex($projection->toXyAll($cur));

        return ['projection' => $projection, 'refIndex' => $refIndex, 'curIndex' => $curIndex];
    }

    /**
     * @param array{projection:Projection,refIndex:?SegmentIndex,curIndex:?SegmentIndex} $context
     */
    private static function lineSide(OsmChange $change, array $context): ?string
    {
        $points = $change->newGeometry !== [] ? $change->newGeometry : $change->oldGeometry;
        if ($points === [] && $change->type === 'node') {
            return 'both';
        }
        $minRef = self::minDistance($points, $context['projection'], $context['refIndex']);
        $minCur = self::minDistance($points, $context['projection'], $context['curIndex']);
        if ($minRef === null && $minCur === null) {
            return null;
        }
        if ($minRef !== null && $minRef <= self::CORRIDOR_M && $minCur !== null && $minCur <= self::CORRIDOR_M) {
            return 'both';
        }
        if ($minRef !== null && ($minCur === null || $minRef <= $minCur)) {
            return 'ref';
        }

        return 'cur';
    }

    /**
     * @param list<LatLon> $points
     */
    private static function minDistance(array $points, Projection $projection, ?SegmentIndex $index): ?float
    {
        if ($index === null || $points === []) {
            return null;
        }
        $min = INF;
        foreach ($points as $point) {
            $hit = $index->nearestBruteForce($projection->toXy($point));
            if ($hit !== null) {
                $min = min($min, $hit->distance);
            }
        }

        return $min === INF ? null : $min;
    }

    private static function geometryChanged(OsmChange $change): bool
    {
        if ($change->action === 'create' || ($change->action === 'delete' && !$change->visible)) {
            return $change->oldGeometry !== [] || $change->newGeometry !== [];
        }
        if (count($change->oldGeometry) !== count($change->newGeometry)) {
            return true;
        }
        foreach ($change->oldGeometry as $i => $point) {
            if (!isset($change->newGeometry[$i]) || !$point->equals($change->newGeometry[$i])) {
                return true;
            }
        }

        return false;
    }

    private static function displayAction(OsmChange $change): string
    {
        if ($change->action === 'delete' && $change->visible) {
            return 'filtered';
        }

        return $change->action;
    }

    private static function geometryLabel(OsmChange $change, bool $changed): string
    {
        if ($change->action === 'create') {
            return 'created';
        }
        if ($change->action === 'delete' && !$change->visible) {
            return 'deleted';
        }
        if ($changed) {
            return 'changed';
        }

        return 'unchanged';
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     * @return list<array{key:string,before:?string,after:?string}>
     */
    private static function formatTagChanges(array $diff): array
    {
        $out = [];
        foreach ($diff['changed'] as $key => [$before, $after]) {
            $out[] = ['key' => $key, 'before' => $before, 'after' => $after];
        }
        foreach ($diff['added'] as $key => $after) {
            $out[] = ['key' => $key, 'before' => null, 'after' => $after];
        }
        foreach ($diff['removed'] as $key => $before) {
            $out[] = ['key' => $key, 'before' => $before, 'after' => null];
        }

        return $out;
    }

    /**
     * @param array{added:array<string,string>,removed:array<string,string>,changed:array<string,array{0:string,1:string}>} $diff
     */
    private static function ruleText(OsmChange $change, array $diff, bool $geomChanged, string $line, bool $isRestriction): string
    {
        if ($isRestriction && $line === 'unknown') {
            return 'Abbiegebeschränkung geändert (Streckenseite nicht nachgewiesen)';
        }
        $where = match ($line) {
            'ref' => ' auf der bisherigen Strecke',
            'cur' => ' auf der neuen Strecke',
            'unknown' => ' (Streckenzuordnung unbekannt)',
            default => ' im gemeinsamen Abschnitt',
        };
        if ($change->action === 'delete' && !$change->visible) {
            return 'Weg gelöscht' . $where;
        }
        if ($change->action === 'create' && isset($change->newTags['highway'])) {
            return 'Neuer Weg' . $where;
        }
        foreach (array_keys($diff['changed']) as $key) {
            if (in_array($key, ['access', 'bicycle', 'vehicle', 'motor_vehicle'], true)) {
                return 'Zugangsregel geändert' . $where;
            }
        }
        if ($geomChanged) {
            return 'Geometrie geändert' . $where;
        }

        return 'Tag-Änderung' . $where;
    }
}