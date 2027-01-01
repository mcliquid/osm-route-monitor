<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\View;
use App\Attribution\CauseAnalyzer;
use App\Attribution\CauseResult;
use App\Attribution\LinkBuilder;
use App\Finding\CauseInvestigationService;
use App\Finding\FindingService;
use App\Finding\FindingStateMachine;
use App\Finding\InvalidTransition;
use App\Geo\BoundingBox;
use App\Geo\Polyline;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Repository\FindingRepository;
use App\Repository\RouteRepository;
use App\Support\ValidationException;

final class FindingController
{
    public function __construct(
        private readonly View $view,
        private readonly FindingRepository $findings,
        private readonly FindingService $service,
        private readonly CauseInvestigationService $causeInvestigation,
        private readonly CauseAnalyzer $causeAnalyzer,
        private readonly RouteRepository $routes,
        private readonly Flash $flash,
        private readonly \App\Http\Csrf $csrf,
    ) {
    }

    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $state = $request->queryString('state');
        $states = $state !== null && $state !== '' ? [$state] : ['open', 'ignored'];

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
        $cause = CauseResult::decode($finding->cause);
        try {
            $window = $this->causeAnalyzer->timeWindow($finding);
            $scopeKey = CauseResult::scopeKey($finding, $window['t1'], $window['t2']);
            if ($cause !== null && ($cause['scope_key'] ?? '') !== $scopeKey) {
                $cause = null;
            }
        } catch (ValidationException) {
            $cause = null;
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
            'cause' => $cause,
            'legacyTitleHint' => self::needsLegacyTitleHint($finding->title),
            'externalLinks' => self::externalLinks($finding, $route),
            'actions' => FindingStateMachine::actionsFor($finding->state),
        ]));
    }

    /** @param array<string,string> $params */
    public function investigateCause(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        try {
            $this->csrf->verify($request);
            $outcome = $this->causeInvestigation->investigate($id);
            if ($outcome === 'cached') {
                $this->flash->add('info', 'Die gespeicherten Untersuchungsergebnisse werden angezeigt.');
            } elseif ($outcome === 'busy') {
                $this->flash->add('info', 'Die Untersuchung läuft bereits oder wurde soeben gestartet.');
            } else {
                $this->flash->add('info', 'Die Ursachenuntersuchung wurde abgeschlossen.');
            }
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());
        }

        return Response::redirect('/findings/' . $id);
    }

    /** @param array<string,string> $params */
    public function transition(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $action = $request->postString('action') ?? '';
        $note = $request->postString('note') ?? '';
        try {
            $this->service->transition($id, $action, $note);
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

    private static function needsLegacyTitleHint(string $title): bool
    {
        return preg_match('/,\s*statt\s+\w+=/u', $title) === 1;
    }

    /**
     * @param ?\App\Repository\RouteRecord $route
     * @return list<array{label:string,url:string}>
     */
    private static function externalLinks(\App\Repository\FindingRecord $finding, ?\App\Repository\RouteRecord $route): array
    {
        $refPoints = Polyline::decode($finding->refGeometry);
        $curPoints = Polyline::decode($finding->curGeometry);
        $points = $curPoints !== [] ? $curPoints : $refPoints;
        if ($points === []) {
            return [];
        }
        $box = BoundingBox::fromPoints($points);
        $center = $box->center();
        $links = [
            ['label' => 'OSM-Karte', 'url' => LinkBuilder::osmMap($center)],
            ['label' => 'iD-Editor', 'url' => LinkBuilder::idEditor($center)],
            ['label' => 'JOSM (Ausschnitt)', 'url' => LinkBuilder::josmLoadAndZoom($box)],
        ];
        if ($route !== null && $refPoints !== []) {
            $start = $refPoints[0];
            $end = $refPoints[count($refPoints) - 1];
            $links[] = [
                'label' => 'BRouter-Web',
                'url' => LinkBuilder::brouterWeb([$start, $end], $route->profile, $center),
            ];
        }

        return $links;
    }
}