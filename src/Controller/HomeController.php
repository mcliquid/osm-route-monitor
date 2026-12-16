<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\Config;
use App\App\View;
use App\Net\NetPolicy;
use App\Net\UsageLimiter;
use App\Notify\Notifier;
use App\Ops\Maintenance;
use App\Repository\FindingRepository;
use App\Repository\ProviderStateRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Http\Request;
use App\Http\Response;

final class HomeController
{
    public function __construct(
        private readonly View $view,
        private readonly RouteRepository $routes,
        private readonly RunRepository $runs,
        private readonly FindingRepository $findings,
        private readonly ProviderStateRepository $providers,
        private readonly UsageLimiter $usage,
        private readonly Maintenance $maintenance,
        private readonly Notifier $notifier,
        private readonly Config $config,
    ) {
    }

    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $open = $this->findings->openCounts();
        $rows = [];
        foreach ($this->routes->listActive() as $route) {
            $rows[] = [
                'route' => $route,
                'last' => $this->runs->lastFinishedCheck($route->id),
                'open' => $open[$route->id] ?? ['major' => 0, 'minor' => 0],
            ];
        }
        $usage = [];
        foreach (['brouter', 'brouter_probe', 'overpass', 'osm_api'] as $key) {
            $usage[$key] = ['used' => $this->usage->used($key), 'limit' => $this->usage->limit($key)];
        }
        $providerRows = [];
        foreach (NetPolicy::PROVIDERS as $name) {
            $providerRows[$name] = $this->providers->get($name);
        }

        return Response::html($this->view->render('routes/index', [
            'title' => 'Übersicht',
            'rows' => $rows,
            'routes' => $this->routes->listActive(),
            'trash' => $this->routes->listDeleted(),
            'providers' => $providerRows,
            'usage' => $usage,
            'lastCron' => $this->maintenance->lastCronAt(),
            'suppressedMails' => $this->notifier->recentlySuppressed(),
            'timezone' => $this->config->string('app.timezone_display'),
        ]));
    }
}
