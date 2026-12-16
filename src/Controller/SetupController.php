<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\View;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Job\JobRunner;
use App\Job\SetupFlow;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Repository\RunAlreadyActive;
use App\Repository\WaypointSetRepository;
use App\Support\ValidationException;

final class SetupController
{
    public function __construct(
        private readonly View $view,
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly WaypointSetRepository $waypointSets,
        private readonly RunRepository $runs,
        private readonly SetupFlow $setup,
        private readonly JobRunner $jobs,
        private readonly Flash $flash,
    ) {
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $route = $this->routes->find((int) ($params['id'] ?? 0));
        if ($route === null || $route->isDeleted()) {
            return Response::html($this->view->render('error', ['title' => 'Nicht gefunden', 'status' => 404, 'message' => 'Die Route wurde nicht gefunden.']), 404);
        }
        $candidate = $this->references->latestCandidate($route->id);
        $setupRun = $this->runs->latestSetup($route->id);
        $set = $candidate !== null
            ? $this->waypointSets->find($candidate->waypointSetId)
            : ($setupRun !== null ? $this->waypointSets->find($setupRun->waypointSetId) : null);

        return Response::html($this->view->render('routes/setup', [
            'title' => 'Einrichtung: ' . $route->name,
            'styles' => ['/assets/vendor/leaflet/leaflet.css'],
            'scripts' => [
                '/assets/vendor/leaflet/leaflet.js',
                '/assets/js/polyline.js',
                '/assets/js/map-common.js',
                '/assets/js/route-editor.js',
            ],
            'route' => $route,
            'candidate' => $candidate,
            'setupRun' => $setupRun,
            'waypointSet' => $set,
            'plan' => $set?->plan,
        ]));
    }

    /** @param array<string,string> $params */
    public function start(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $mode = $request->postString('mode') ?? 'auto';
        try {
            $this->setup->start($id, $mode === 'rebase' ? 'rebase' : 'auto');
            $this->jobs->runLocked(15);
            $this->flash->add('info', 'Die Einrichtung wurde gestartet.');
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());
        } catch (RunAlreadyActive) {
            $this->flash->add('error', 'Es läuft bereits ein Setup oder eine Prüfung für diese Route.');
        }

        return Response::redirect('/routes/' . $id . '/setup');
    }

    /** @param array<string,string> $params */
    public function saveWaypoints(Request $request, array $params = []): Response
    {
        $routeId = (int) ($request->postString('route_id') ?? 0);
        $raw = $request->postString('waypoints') ?? '[]';
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new ValidationException('Ungültige Stützpunkt-Daten.');
            }
            /** @var list<array{lat:float,lon:float,locked?:bool}> $points */
            $points = [];
            foreach ($decoded as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $points[] = [
                    'lat' => (float) ($row['lat'] ?? 0),
                    'lon' => (float) ($row['lon'] ?? 0),
                    'locked' => !empty($row['locked']),
                ];
            }
            $this->setup->saveWaypoints($routeId, $points);
            $this->jobs->runLocked(15);
            $this->flash->add('info', 'Stützpunkte gespeichert – Neuberechnung läuft.');
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());
        } catch (RunAlreadyActive) {
            $this->flash->add('error', 'Es läuft bereits ein Setup oder eine Prüfung für diese Route.');
        } catch (\JsonException) {
            $this->flash->add('error', 'Ungültige Stützpunkt-Daten.');
        }

        return Response::redirect('/routes/' . $routeId . '/setup');
    }

    /** @param array<string,string> $params */
    public function confirm(Request $request, array $params = []): Response
    {
        $routeId = (int) ($request->postString('route_id') ?? 0);
        $referenceId = (int) ($request->postString('reference_id') ?? 0);
        $reviewed = ($request->postString('reviewed') ?? '') === '1';
        try {
            $this->setup->confirm($routeId, $referenceId, $reviewed);
            $this->flash->add('info', 'Die Referenz wurde bestätigt. Die Route ist jetzt aktiv.');
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());

            return Response::redirect('/routes/' . $routeId . '/setup');
        }

        return Response::redirect('/routes/' . $routeId);
    }
}
