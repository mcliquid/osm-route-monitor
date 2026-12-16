<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Repository\AttributionRepository;
use App\Repository\DeviationRepository;
use App\Repository\FindingRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Repository\WaypointSetRepository;

final class ApiController
{
    public function __construct(
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly RunRepository $runs,
        private readonly WaypointSetRepository $waypointSets,
        private readonly FindingRepository $findings,
        private readonly DeviationRepository $deviations,
        private readonly AttributionRepository $attributions,
    ) {
    }

    /** @param array<string,string> $params */
    public function routeMap(Request $request, array $params = []): Response
    {
        $route = $this->routes->find((int) ($params['id'] ?? 0));
        if ($route === null) {
            return Response::json(['error' => 'Nicht gefunden.'], 404);
        }
        $reference = $this->references->current($route->id);
        $candidate = $this->references->latestCandidate($route->id);
        $latest = $this->runs->latestGeometry($route->id);
        $setId = $reference?->waypointSetId ?? $candidate?->waypointSetId;

        return Response::json([
            'gpx' => $route->gpxGeometry,
            'reference' => $reference?->geometry,
            'candidate' => $candidate?->geometry,
            'current' => $latest,
            'waypoints' => $setId === null ? [] : $this->waypoints($setId),
        ]);
    }

    /** @param array<string,string> $params */
    public function runMap(Request $request, array $params = []): Response
    {
        $run = $this->runs->find((int) ($params['id'] ?? 0));
        if ($run === null) {
            return Response::json(['error' => 'Nicht gefunden.'], 404);
        }
        $reference = $run->referenceId === null ? null : $this->references->find($run->referenceId);
        $deviations = [];
        foreach ($this->deviations->forRun($run->id) as $d) {
            $deviations[] = [
                'id' => $d->id,
                'kind' => $d->kind,
                'ref_part' => $d->refPart,
                'cur_part' => $d->curPart,
            ];
        }

        $route = $this->routes->find($run->routeId);

        return Response::json([
            'status' => $run->status,
            'chunks_done' => $run->chunksDone,
            'chunks_total' => $run->chunksTotal,
            'gpx' => $route?->gpxGeometry,
            'reference' => $reference?->geometry,
            'current' => $run->geometry,
            'deviations' => $deviations,
            'waypoints' => $this->waypoints($run->waypointSetId),
        ]);
    }

    /** @param array<string,string> $params */
    public function findingMap(Request $request, array $params = []): Response
    {
        $finding = $this->findings->find((int) ($params['id'] ?? 0));
        if ($finding === null) {
            return Response::json(['error' => 'Nicht gefunden.'], 404);
        }
        $deviation = $finding->latestDeviationId === null ? null : $this->deviations->find($finding->latestDeviationId);
        $candidates = [];
        if ($deviation !== null) {
            $attribution = $this->attributions->forDeviation($deviation->id);
            if ($attribution !== null) {
                foreach ($this->attributions->candidates($attribution->id) as $c) {
                    $candidates[] = [
                        'osm_type' => $c->osmType,
                        'osm_id' => $c->osmId,
                        'action' => $c->action,
                        'old_geometry' => $c->oldGeometry,
                        'new_geometry' => $c->newGeometry,
                        'score' => $c->score,
                    ];
                }
            }
        }

        return Response::json([
            'ref_part' => $deviation?->refPart,
            'cur_part' => $deviation?->curPart,
            'candidates' => $candidates,
        ]);
    }

    /** @return list<array{lat:float,lon:float,locked:bool,risky:bool,suspicious:bool}> */
    private function waypoints(int $setId): array
    {
        $set = $this->waypointSets->find($setId);
        if ($set === null) {
            return [];
        }
        $out = [];
        foreach ($set->plan->waypoints as $w) {
            $out[] = [
                'lat' => $w->point->lat,
                'lon' => $w->point->lon,
                'locked' => $w->locked,
                'risky' => $w->risky,
                'suspicious' => $w->suspicious,
            ];
        }

        return $out;
    }
}
