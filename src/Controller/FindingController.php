<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\View;
use App\Finding\FindingService;
use App\Finding\FindingStateMachine;
use App\Finding\InvalidTransition;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Repository\AttributionRepository;
use App\Repository\ChangesetRepository;
use App\Repository\DeviationRepository;
use App\Repository\FindingRepository;
use App\Repository\RouteRepository;
use App\Support\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

final class FindingController
{
    public function __construct(
        private readonly View $view,
        private readonly FindingRepository $findings,
        private readonly FindingService $service,
        private readonly DeviationRepository $deviations,
        private readonly AttributionRepository $attributions,
        private readonly ChangesetRepository $changesets,
        private readonly RouteRepository $routes,
        private readonly Flash $flash,
    ) {
    }

    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $state = $request->queryString('state');
        $states = $state !== null && $state !== '' ? [$state] : ['open', 'accepted', 'ignored', 'osm_error'];

        return Response::html($this->view->render('findings/index', [
            'title' => 'Meldungen',
            'items' => $this->findings->listWithRoute($states),
            'filter' => $state,
        ]));
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $finding = $this->findings->find((int) ($params['id'] ?? 0));
        if ($finding === null) {
            return Response::html($this->view->render('error', ['title' => 'Nicht gefunden', 'status' => 404, 'message' => 'Die Meldung wurde nicht gefunden.']), 404);
        }
        $route = $this->routes->find($finding->routeId);
        $deviation = $finding->latestDeviationId === null ? null : $this->deviations->find($finding->latestDeviationId);
        $attribution = $deviation === null ? null : $this->attributions->forDeviation($deviation->id);
        $candidates = $attribution === null ? [] : $this->attributions->candidates($attribution->id);
        $changesetIds = [];
        foreach ($candidates as $c) {
            if ($c->changesetId !== null) {
                $changesetIds[] = $c->changesetId;
            }
        }

        return Response::html($this->view->render('findings/show', [
            'title' => $finding->title,
            'styles' => ['/assets/vendor/leaflet/leaflet.css'],
            'scripts' => [
                '/assets/vendor/leaflet/leaflet.js',
                '/assets/js/polyline.js',
                '/assets/js/map-common.js',
                '/assets/js/finding-view.js',
            ],
            'finding' => $finding,
            'route' => $route,
            'deviation' => $deviation,
            'attribution' => $attribution,
            'candidates' => $candidates,
            'changesets' => $this->changesets->findMany($changesetIds),
            'events' => $this->findings->events($finding->id),
            'actions' => FindingStateMachine::actionsFor($finding->state),
        ]));
    }

    /** @param array<string,string> $params */
    public function transition(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $action = $request->postString('action') ?? '';
        $note = $request->postString('note') ?? '';
        $ignoreUntil = null;
        $rawUntil = $request->postString('ignore_until');
        if ($rawUntil !== null && $rawUntil !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $rawUntil, new DateTimeZone('UTC'));
            if ($parsed === false) {
                $this->flash->add('error', 'Ungültiges Ablaufdatum.');

                return Response::redirect('/findings/' . $id);
            }
            $ignoreUntil = $parsed->setTime(23, 59, 59);
        }
        try {
            $this->service->transition($id, $action, $note, $ignoreUntil);
            $this->flash->add('info', 'Die Meldung wurde aktualisiert.');
        } catch (InvalidTransition $e) {
            return Response::html($this->view->render('error', [
                'title' => 'Aktion nicht möglich',
                'status' => 409,
                'message' => $e->getMessage(),
            ]), 409);
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());
        }

        return Response::redirect('/findings/' . $id);
    }
}
