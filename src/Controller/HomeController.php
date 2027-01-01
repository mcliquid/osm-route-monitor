<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\Config;
use App\App\View;
use App\Http\Csrf;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Net\NetPolicy;
use App\Net\UsageLimiter;
use App\Notify\Notifier;
use App\Ops\Maintenance;
use App\Repository\FindingRepository;
use App\Repository\ProviderStateRepository;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;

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
        private readonly Csrf $csrf,
        private readonly Flash $flash,
    ) {
    }

    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        unset($request, $params);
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
        foreach (['brouter', 'overpass', 'osm_api'] as $key) {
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
            'providers' => $providerRows,
            'usage' => $usage,
            'lastCron' => $this->maintenance->lastCronAt(),
            'suppressedMails' => $this->notifier->recentlySuppressed(),
            'timezone' => $this->config->string('app.timezone_display'),
        ]));
    }

    /** @param array<string,string> $params */
    public function releaseProvider(Request $request, array $params = []): Response
    {
        unset($params);
        $this->csrf->verify($request);
        $provider = $request->postString('provider') ?? NetPolicy::BROUTER;
        if (!in_array($provider, NetPolicy::PROVIDERS, true)) {
            $this->flash->add('error', 'Unbekannter Anbieter.');

            return Response::redirect('/');
        }
        $this->providers->recordSuccess($provider);
        $label = match ($provider) {
            NetPolicy::OVERPASS => 'Overpass',
            NetPolicy::OSM_API => 'OSM-API',
            default => 'BRouter',
        };
        $this->flash->add('info', $label . ' manuell freigegeben.');

        return Response::redirect('/');
    }
}