<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribution\CauseAnalyzer;
use App\Attribution\CauseResult;
use App\Http\Request;
use App\Http\Response;
use App\Repository\FindingRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
final class ApiController
{
    public function __construct(
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly RunRepository $runs,
        private readonly FindingRepository $findings,
        private readonly CauseAnalyzer $causeAnalyzer,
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
        $waypointsJson = $reference?->waypointsJson ?? $candidate?->waypointsJson;

        return Response::json([
            'gpx' => $route->gpxGeometry,
            'reference' => $reference?->geometry,
            'candidate' => $candidate?->geometry,
            'current' => $latest,
            'waypoints' => $waypointsJson === null ? [] : $this->waypointsFromJson($waypointsJson),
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
        foreach ($this->findings->forRoute($run->routeId, [], 200) as $finding) {
            if ($finding->lastSeenRunId !== $run->id) {
                continue;
            }
            $deviations[] = [
                'id' => $finding->id,
                'kind' => $finding->kind,
                'ref_part' => $finding->refGeometry,
                'cur_part' => $finding->curGeometry,
            ];
        }

        $route = $this->routes->find($run->routeId);

        return Response::json([
            'status' => $run->status,
            'chunks_done' => $run->chunksDone,
            'chunks_total' => $run->chunksTotal,
            'gpx' => $route?->gpxGeometry,
            'reference' => $reference?->geometry,
            'current' => $run->geometry(),
            'deviations' => $deviations,
            'waypoints' => $this->waypointsFromJson($run->waypointsJson),
        ]);
    }

    /** @param array<string,string> $params */
    public function findingMap(Request $request, array $params = []): Response
    {
        $finding = $this->findings->find((int) ($params['id'] ?? 0));
        if ($finding === null) {
            return Response::json(['error' => 'Nicht gefunden.'], 404);
        }

        $candidates = [];
        $cause = CauseResult::decode($finding->cause);
        $scopeOk = false;
        try {
            $window = $this->causeAnalyzer->timeWindow($finding);
            $scopeOk = $cause !== null
                && ($cause['scope_key'] ?? '') === CauseResult::scopeKey($finding, $window['t1'], $window['t2']);
        } catch (\App\Support\ValidationException) {
            $scopeOk = false;
        }
        if ($scopeOk) {
            foreach ($cause['items'] ?? [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $candidates[] = [
                    'osm_type' => (string) ($item['type'] ?? ''),
                    'osm_id' => (int) ($item['id'] ?? 0),
                    'action' => (string) ($item['action'] ?? 'modify'),
                    'old_geometry' => $item['old_geometry'] ?? null,
                    'new_geometry' => $item['new_geometry'] ?? null,
                ];
            }
        }

        return Response::json([
            'ref_part' => $finding->refGeometry,
            'cur_part' => $finding->curGeometry,
            'candidates' => $candidates,
        ]);
    }

    /** @return list<array{lat:float,lon:float,locked:bool,risky:bool,suspicious:bool}> */
    private function waypointsFromJson(string $json): array
    {
        $plan = \App\Planning\WaypointPlan::fromJson($json);
        $out = [];
        foreach ($plan->waypoints as $w) {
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