<?php

declare(strict_types=1);

namespace App\Routes;

use App\Db\Database;
use App\Geo\Polyline;
use App\Gpx\GpxValidator;
use App\Gpx\GpxWriter;
use App\Repository\NewRoute;
use App\Repository\ReferenceRepository;
use App\Repository\RouteRecord;
use App\Repository\RouteRepository;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Logger;
use App\Support\Time;
use App\Support\ValidationException;
use Throwable;

/**
 * Route management: upload, edit, trash, restore, purge and downloads (SPECIFICATION sections 4.1-4.3).
 */
final class RouteService
{
    public const NAME_MAX = 120;
    public const DESCRIPTION_MAX = 2000;
    public const INTERVAL_MIN_DAYS = 2;
    public const INTERVAL_MAX_DAYS = 60;

    /** @param string $defaultProfile routing.profile_default */
    public function __construct(
        private readonly Database $db,
        private readonly RouteRepository $routes,
        private readonly ReferenceRepository $references,
        private readonly RunRepository $runs,
        private readonly GpxStorage $storage,
        private readonly GpxValidator $validator,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly string $defaultProfile,
    ) {
    }

    /**
     * @throws ValidationException German message, safe to show
     */
    public function create(
        string $name,
        string $description,
        string $profile,
        int $intervalDays,
        string $content,
        string $originalName,
    ): RouteCreated {
        [$name, $description] = $this->validateFields($name, $description, $intervalDays);
        if (!in_array($profile, Profiles::choices($this->defaultProfile), true)) {
            throw new ValidationException('Das Routing-Profil ist nicht erlaubt.');
        }

        $import = $this->validator->validate($content);
        $now = Time::iso($this->clock->now());
        $id = $this->db->transaction(function () use ($name, $description, $profile, $intervalDays, $content, $originalName, $import, $now): int {
            $id = $this->routes->insert(new NewRoute(
                $name,
                $description,
                $profile,
                $intervalDays,
                $import->sha256,
                self::displayFileName($originalName),
                Polyline::encode($import->simplified),
                $import->lengthM,
                $import->isLoop,
                $import->bbox->toJson(),
                $now,
            ));
            try {
                $this->routes->updateGpxPath($id, $this->storage->store($id, $import->sha256, $content));
            } catch (Throwable $e) {
                $this->storage->deleteRoute($id); // the transaction rolls the row back
                throw $e;
            }

            return $id;
        });
        $this->logger->info('route created', ['route_id' => $id, 'points' => $import->rawPointCount, 'length_m' => (int) $import->lengthM]);

        return new RouteCreated($id, $import->warnings);
    }

    /**
     * Rename / describe / change the interval. A changed interval of an active route moves the next check to
     * last check + new interval, but never earlier than one hour from now (section 4.3).
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function update(int $id, string $name, string $description, int $intervalDays): void
    {
        $route = $this->require($id);
        if ($route->isDeleted()) {
            throw new ValidationException('Die Route liegt im Papierkorb und kann nicht bearbeitet werden.');
        }
        [$name, $description] = $this->validateFields($name, $description, $intervalDays);

        $now = $this->clock->now();
        $next = $route->nextCheckAt;
        if ($intervalDays !== $route->checkIntervalDays && $route->status === 'active' && $route->nextCheckAt !== null) {
            $base = $route->lastCheckAt !== null
                ? Time::parse($route->lastCheckAt)
                : Time::parse($route->nextCheckAt)->modify('-' . $route->checkIntervalDays . ' days');
            $candidate = $base->modify('+' . $intervalDays . ' days');
            $earliest = $now->modify('+1 hour');
            $next = Time::iso($candidate < $earliest ? $earliest : $candidate);
        }

        $this->routes->updateDetails($id, $name, $description, $intervalDays, $next, Time::iso($now));
    }

    /**
     * Soft delete: trash flag, status paused, running runs cancelled.
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function delete(int $id): void
    {
        $route = $this->require($id);
        if ($route->isDeleted()) {
            throw new ValidationException('Die Route liegt bereits im Papierkorb.');
        }
        $now = Time::iso($this->clock->now());
        $this->db->transaction(function () use ($id, $now): void {
            $this->routes->cancelActiveRuns($id, $now);
            $this->routes->markDeleted($id, $now);
        });
        $this->logger->info('route deleted', ['route_id' => $id]);
    }

    /**
     * Pause an active route: clear the schedule and cancel any active runs.
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function pause(int $id): void
    {
        $route = $this->require($id);
        if ($route->isDeleted()) {
            throw new ValidationException('Die Route liegt im Papierkorb und kann nicht pausiert werden.');
        }
        if ($route->status !== 'active') {
            throw new ValidationException('Nur aktive Routen können pausiert werden.');
        }
        $now = Time::iso($this->clock->now());
        $this->db->transaction(function () use ($id, $now): void {
            $this->routes->cancelActiveRuns($id, $now);
            $this->routes->setStatusAndNextCheck($id, 'paused', null, $now);
        });
        $this->logger->info('route paused', ['route_id' => $id]);
    }

    /**
     * Resume a paused route. With a confirmed reference it becomes active again; otherwise it returns to
     * awaiting_confirmation (if a candidate exists) or draft.
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function resume(int $id): void
    {
        $route = $this->require($id);
        if ($route->isDeleted()) {
            throw new ValidationException('Die Route liegt im Papierkorb und kann nicht fortgesetzt werden.');
        }
        if ($route->status !== 'paused') {
            throw new ValidationException('Nur pausierte Routen können fortgesetzt werden.');
        }
        $now = $this->clock->now();
        $nowIso = Time::iso($now);
        if ($route->currentReferenceId !== null) {
            $next = Time::iso($now->modify('+' . $route->checkIntervalDays . ' days'));
            $this->routes->setStatusAndNextCheck($id, 'active', $next, $nowIso);
            $this->logger->info('route resumed', ['route_id' => $id, 'status' => 'active']);

            return;
        }
        $status = $this->references->latestCandidate($id) !== null ? 'awaiting_confirmation' : 'draft';
        $this->routes->setStatusAndNextCheck($id, $status, null, $nowIso);
        $this->logger->info('route resumed', ['route_id' => $id, 'status' => $status]);
    }

    /**
     * Back from the trash. The route stays paused if it has a confirmed reference (resuming is a separate
     * action); without one it returns to the draft state. (Deviation: section 4.3 does not define the status
     * after restoring.)
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function restore(int $id): void
    {
        $route = $this->require($id);
        if (!$route->isDeleted()) {
            throw new ValidationException('Die Route liegt nicht im Papierkorb.');
        }
        $this->routes->markRestored($id, $route->currentReferenceId !== null ? 'paused' : 'draft', Time::iso($this->clock->now()));
        $this->logger->info('route restored', ['route_id' => $id]);
    }

    /**
     * Permanent deletion: only from the trash and only with the exact route name typed as confirmation.
     *
     * @throws RouteNotFound
     * @throws ValidationException
     */
    public function purge(int $id, string $confirmName): void
    {
        $route = $this->require($id);
        if (!$route->isDeleted()) {
            throw new ValidationException('Nur Routen im Papierkorb können endgültig gelöscht werden.');
        }
        if (trim($confirmName) !== $route->name) {
            throw new ValidationException('Der eingegebene Name stimmt nicht mit dem Routennamen überein.');
        }
        $this->db->transaction(function () use ($id): void {
            $this->routes->purge($id);
        });
        $this->storage->deleteRoute($id);
        $this->logger->info('route purged', ['route_id' => $id]);
    }

    /**
     * GPX bytes for a download, or null if there is nothing to download yet.
     * "original" is byte-identical to the upload; the others are generated GPX 1.1.
     */
    public function download(RouteRecord $route, string $kind): ?string
    {
        switch ($kind) {
            case 'original':
                return $this->storage->read($route->gpxPath);
            case 'reference':
                $encoded = $this->references->currentGeometry($route->id);

                return $encoded === null ? null : GpxWriter::write(Polyline::decode($encoded), $route->name . ' (Referenz)');
            case 'current':
                $encoded = $this->runs->latestGeometry($route->id);

                return $encoded === null ? null : GpxWriter::write(Polyline::decode($encoded), $route->name . ' (aktuelles Routing)');
            default:
                return null;
        }
    }

    /**
     * @return array{0: string, 1: string} trimmed name and description
     * @throws ValidationException
     */
    private function validateFields(string $name, string $description, int $intervalDays): array
    {
        $name = trim($name);
        $description = trim($description);
        $nameLength = mb_strlen($name);
        if ($nameLength < 1 || $nameLength > self::NAME_MAX) {
            throw new ValidationException('Der Name muss zwischen 1 und ' . self::NAME_MAX . ' Zeichen lang sein.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $name) === 1 || preg_match('//u', $name) !== 1) {
            throw new ValidationException('Der Name enthält ungültige Zeichen.');
        }
        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            throw new ValidationException('Die Beschreibung darf höchstens ' . self::DESCRIPTION_MAX . ' Zeichen lang sein.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $description) === 1 || preg_match('//u', $description) !== 1) {
            throw new ValidationException('Die Beschreibung enthält ungültige Zeichen.');
        }
        if ($intervalDays < self::INTERVAL_MIN_DAYS || $intervalDays > self::INTERVAL_MAX_DAYS) {
            throw new ValidationException('Das Prüfintervall muss zwischen ' . self::INTERVAL_MIN_DAYS . ' und ' . self::INTERVAL_MAX_DAYS . ' Tagen liegen.');
        }

        return [$name, $description];
    }

    /** Client file name for display only: base name, no control characters, bounded length. */
    private static function displayFileName(string $clientName): string
    {
        $base = basename(str_replace('\\', '/', $clientName));
        $base = (string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($base, 'UTF-8'));
        $base = mb_substr($base, 0, 200);

        return $base === '' ? 'route.gpx' : $base;
    }

    /** @throws RouteNotFound */
    private function require(int $id): RouteRecord
    {
        return $this->routes->find($id) ?? throw new RouteNotFound('Route not found: ' . $id);
    }
}
