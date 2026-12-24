<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\View;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ChunkRepository;
use App\Repository\FindingRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;

final class RunController
{
    public function __construct(
        private readonly View $view,
        private readonly RunRepository $runs,
        private readonly RouteRepository $routes,
        private readonly ChunkRepository $chunks,
        private readonly FindingRepository $findings,
    ) {
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $run = $this->runs->find((int) ($params['id'] ?? 0));
        if ($run === null) {
            return Response::html($this->view->render('error', ['title' => 'Nicht gefunden', 'status' => 404, 'message' => 'Der Lauf wurde nicht gefunden.']), 404);
        }
        $route = $this->routes->find($run->routeId);
        $findings = array_values(array_filter(
            $this->findings->forRoute($run->routeId, [], 100),
            static fn ($f) => $f->lastSeenRunId === $run->id,
        ));

        return Response::html($this->view->render('runs/show', [
            'title' => 'Lauf #' . $run->id,
            'styles' => ['/assets/vendor/leaflet/leaflet.css'],
            'scripts' => [
                '/assets/vendor/leaflet/leaflet.js',
                '/assets/js/polyline.js',
                '/assets/js/map-common.js',
                '/assets/js/run-view.js',
            ],
            'run' => $run,
            'route' => $route,
            'chunks' => $this->chunks->forRun($run->id),
            'findings' => $findings,
        ]));
    }
}