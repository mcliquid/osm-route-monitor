<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\Config;
use App\App\View;
use App\Gpx\GpxLimits;
use App\Http\Flash;
use App\Http\Request;
use App\Http\Response;
use App\Http\UploadedFile;
use App\Job\JobRunner;
use App\Job\Scheduler;
use App\Job\SetupFlow;
use App\Repository\FindingRepository;
use App\Repository\RouteRecord;
use App\Repository\RouteRepository;
use App\Repository\RunAlreadyActive;
use App\Repository\RunRepository;
use App\Routes\Profiles;
use App\Routes\RouteNotFound;
use App\Routes\RouteService;
use App\Support\ValidationException;

/**
 * Route management pages: upload, detail, rename, trash, restore, purge and GPX downloads.
 * Every state change is a POST (CSRF is enforced by the kernel) followed by a redirect.
 */
final class RouteController
{
    public function __construct(
        private readonly View $view,
        private readonly RouteRepository $routes,
        private readonly RouteService $service,
        private readonly RunRepository $runs,
        private readonly FindingRepository $findings,
        private readonly Scheduler $scheduler,
        private readonly SetupFlow $setup,
        private readonly JobRunner $jobs,
        private readonly Flash $flash,
        private readonly Config $config,
    ) {
    }

    /** @param array<string,string> $params */
    public function newForm(Request $request, array $params = []): Response
    {
        return $this->formPage(null, [
            'name' => '',
            'description' => '',
            'profile' => $this->config->string('routing.profile_default'),
            'interval_days' => (string) $this->config->int('schedule.interval_days_default'),
        ]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params = []): Response
    {
        $values = [
            'name' => $request->postString('name') ?? '',
            'description' => $request->postString('description') ?? '',
            'profile' => $request->postString('profile') ?? '',
            'interval_days' => $request->postString('interval_days') ?? '',
        ];

        try {
            $file = $request->file('gpx');
            $content = $this->uploadedContent($file);
            $created = $this->service->create(
                $values['name'],
                $values['description'],
                $values['profile'],
                self::interval($values['interval_days']),
                $content,
                $file?->clientName ?? '',
            );
        } catch (ValidationException $e) {
            return $this->formPage($e->getMessage(), $values, 422);
        }

        foreach ($created->warnings as $warning) {
            $this->flash->add('warning', $warning);
        }
        $this->flash->add('info', 'Die Route wurde angelegt. Als Nächstes die Einrichtung starten, um Stützpunkte und Referenz zu berechnen.');

        return Response::redirect('/routes/' . $created->id);
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $route = $this->routes->find((int) ($params['id'] ?? 0));
        if ($route === null) {
            return $this->notFound();
        }

        $open = $this->findings->openCounts()[$route->id] ?? ['major' => 0, 'minor' => 0];

        return Response::html($this->view->render('routes/show', [
            'title' => $route->name,
            'styles' => ['/assets/vendor/leaflet/leaflet.css'],
            'scripts' => [
                '/assets/vendor/leaflet/leaflet.js',
                '/assets/js/polyline.js',
                '/assets/js/map-common.js',
                '/assets/js/route-show.js',
            ],
            'route' => $route,
            'profiles' => Profiles::choices($this->config->string('routing.profile_default')),
            'intervalMin' => RouteService::INTERVAL_MIN_DAYS,
            'intervalMax' => RouteService::INTERVAL_MAX_DAYS,
            'hasReference' => $route->currentReferenceId !== null,
            'runs' => $this->runs->forRoute($route->id),
            'requestCounts' => $this->runs->requestCounts($route->id),
            'openMajor' => $open['major'],
            'openMinor' => $open['minor'],
            'activeRun' => $this->runs->activeForRoute($route->id),
        ]));
    }

    /** @param array<string,string> $params */
    public function pause(Request $request, array $params = []): Response
    {
        return $this->mutate($params, function (int $id): string {
            $this->service->pause($id);

            return 'Die Route wurde pausiert.';
        });
    }

    /** @param array<string,string> $params */
    public function resume(Request $request, array $params = []): Response
    {
        return $this->mutate($params, function (int $id): string {
            $this->service->resume($id);

            return 'Die Route wurde fortgesetzt.';
        });
    }

    /** @param array<string,string> $params */
    public function check(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $force = ($request->postString('force') ?? '') === '1';
        $result = $this->scheduler->enqueueManual($id, $force);
        if (!$result->ok()) {
            $this->flash->add('error', $result->message);
        } else {
            $this->jobs->runLocked(15);
            $this->flash->add('info', $result->message);
        }

        return Response::redirect('/routes/' . $id);
    }

    /** @param array<string,string> $params */
    public function rebase(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        try {
            $this->setup->start($id, 'rebase');
            $this->jobs->runLocked(15);
            $this->flash->add('info', 'Neue Referenz wird berechnet.');
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());

            return Response::redirect('/routes/' . $id);
        } catch (RunAlreadyActive) {
            $this->flash->add('error', 'Es läuft bereits ein Setup oder eine Prüfung für diese Route.');

            return Response::redirect('/routes/' . $id);
        }

        return Response::redirect('/routes/' . $id . '/setup');
    }

    /** @param array<string,string> $params */
    public function rename(Request $request, array $params = []): Response
    {
        return $this->mutate($params, function (int $id) use ($request): string {
            $this->service->update(
                $id,
                $request->postString('name') ?? '',
                $request->postString('description') ?? '',
                self::interval($request->postString('interval_days') ?? ''),
            );

            return 'Die Änderungen wurden gespeichert.';
        });
    }

    /** @param array<string,string> $params */
    public function delete(Request $request, array $params = []): Response
    {
        return $this->mutate($params, function (int $id): string {
            $this->service->delete($id);

            return 'Die Route wurde in den Papierkorb verschoben.';
        });
    }

    /** @param array<string,string> $params */
    public function restore(Request $request, array $params = []): Response
    {
        return $this->mutate($params, function (int $id): string {
            $this->service->restore($id);

            return 'Die Route wurde wiederhergestellt.';
        });
    }

    /** @param array<string,string> $params */
    public function purge(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        try {
            $this->service->purge($id, $request->postString('confirm_name') ?? '');
        } catch (RouteNotFound) {
            return $this->notFound();
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());

            return Response::redirect('/routes/' . $id);
        }
        $this->flash->add('info', 'Die Route wurde endgültig gelöscht.');

        return Response::redirect('/');
    }

    /** @param array<string,string> $params */
    public function download(Request $request, array $params = []): Response
    {
        $route = $this->routes->find((int) ($params['id'] ?? 0));
        $kind = $params['kind'] ?? '';
        if ($route === null) {
            return $this->notFound();
        }
        $content = $this->service->download($route, $kind);
        if ($content === null) {
            return $this->notFound('Diese Datei ist (noch) nicht vorhanden.');
        }

        return Response::download($content, 'application/gpx+xml; charset=UTF-8', self::downloadName($route, $kind));
    }

    /**
     * @param array<string,string> $params
     * @param callable(int): string $action returns the success message
     */
    private function mutate(array $params, callable $action): Response
    {
        $id = (int) ($params['id'] ?? 0);
        try {
            $this->flash->add('info', $action($id));
        } catch (RouteNotFound) {
            return $this->notFound();
        } catch (ValidationException $e) {
            $this->flash->add('error', $e->getMessage());
        }

        return Response::redirect('/routes/' . $id);
    }

    /**
     * @param array<string,string> $values
     */
    private function formPage(?string $error, array $values, int $status = 200): Response
    {
        $default = $this->config->string('routing.profile_default');
        $limits = GpxLimits::fromConfig($this->config);

        return Response::html($this->view->render('routes/new', [
            'title' => 'Neue Route',
            'error' => $error,
            'values' => $values,
            'profiles' => Profiles::choices($default),
            'intervalMin' => RouteService::INTERVAL_MIN_DAYS,
            'intervalMax' => RouteService::INTERVAL_MAX_DAYS,
            'maxMegabytes' => rtrim(rtrim(number_format($limits->maxBytes / 1048576, 1, ',', '.'), '0'), ','),
        ]), $status);
    }

    /** @throws ValidationException */
    private function uploadedContent(?UploadedFile $file): string
    {
        if ($file === null) {
            throw new ValidationException('Bitte eine GPX-Datei auswählen.');
        }
        switch ($file->error) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                throw new ValidationException('Bitte eine GPX-Datei auswählen.');
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new ValidationException('Die Datei ist größer als vom Server erlaubt.');
            case UPLOAD_ERR_PARTIAL:
                throw new ValidationException('Die Datei wurde nur teilweise hochgeladen. Bitte erneut versuchen.');
            default:
                throw new ValidationException('Der Upload ist fehlgeschlagen (Fehlercode ' . $file->error . ').');
        }

        // Read at most max_bytes + 1 so that an oversized file is reported by the validator without being loaded.
        return $file->content($this->config->int('gpx.max_bytes'));
    }

    /** @throws ValidationException */
    private static function interval(string $value): int
    {
        if (preg_match('/^\d{1,3}$/', trim($value)) !== 1) {
            throw new ValidationException('Das Prüfintervall muss eine ganze Zahl (Tage) sein.');
        }

        return (int) trim($value);
    }

    private static function downloadName(RouteRecord $route, string $kind): string
    {
        $slug = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $route->name);
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $slug), '-');

        return ($slug === '' ? 'route-' . $route->id : $slug) . '-' . $kind . '.gpx';
    }

    private function notFound(string $message = 'Die Route wurde nicht gefunden.'): Response
    {
        return Response::html($this->view->render('error', [
            'status' => 404,
            'title' => 'Nicht gefunden',
            'message' => $message,
        ]), 404);
    }
}
