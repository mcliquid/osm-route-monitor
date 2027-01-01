<?php

declare(strict_types=1);

namespace App\Finding;

use App\Attribution\AdiffParser;
use App\Attribution\CauseAnalyzer;
use App\Attribution\CauseResult;
use App\Attribution\OsmApiReader;
use App\Attribution\OverpassCauseQuery;
use App\Net\BudgetExceeded;
use App\Net\CircuitOpen;
use App\Net\LimitReached;
use App\Net\NetPolicy;
use App\Net\NetworkException;
use App\Net\PoliteHttp;
use App\Ops\WorkerLock;
use App\Repository\FindingRecord;
use App\Repository\FindingRepository;
use App\Repository\ReferenceRepository;
use App\Repository\RunRepository;
use App\Support\Clock;
use App\Support\Time;
use App\Support\ValidationException;

final class CauseInvestigationService
{
    public function __construct(
        private readonly FindingRepository $findings,
        private readonly RunRepository $runs,
        private readonly ReferenceRepository $references,
        private readonly CauseAnalyzer $analyzer,
        private readonly PoliteHttp $http,
        private readonly OsmApiReader $osm,
        private readonly WorkerLock $workerLock,
        private readonly Clock $clock,
        private readonly string $overpassUrl,
        private readonly string $publicReferer,
        private readonly int $analysisBudgetS = 45,
    ) {
    }

    /**
     * @return 'cached'|'busy'|'ok'|'error'
     */
    public function investigate(int $findingId): string
    {
        if (!$this->workerLock->tryAcquire()) {
            throw new ValidationException('Gerade läuft eine Prüfung. Bitte in einem Moment erneut versuchen.');
        }
        try {
            return $this->investigateLocked($findingId);
        } finally {
            $this->workerLock->release();
        }
    }

    private function investigateLocked(int $findingId): string
    {
        $finding = $this->findings->find($findingId);
        if ($finding === null) {
            throw new ValidationException('Die Meldung wurde nicht gefunden.');
        }
        $stored = CauseResult::decode($finding->cause);
        if (CauseResult::isCurrent($stored, $finding->fingerprint)) {
            return 'cached';
        }
        if ($stored !== null && ($stored['status'] ?? '') === CauseResult::STATUS_RUNNING) {
            return 'busy';
        }

        $now = Time::iso($this->clock->now());
        if (!$this->findings->claimCauseInvestigation($findingId, $finding->fingerprint, $now)) {
            return 'busy';
        }

        $deadline = $this->clock->now()->modify('+' . $this->analysisBudgetS . ' seconds');
        $this->http->setDeadline($deadline);
        try {
            $reference = $this->references->find($finding->referenceId);
            $discover = $this->runs->find($finding->firstRunId);
            $payload = $this->analyzer->investigate(
                $finding,
                $reference,
                $discover,
                function (string $query): string {
                    return $this->fetchOverpass($query);
                },
                $this->osm,
                $reference?->engineVersion,
                $discover?->engineVersion,
            );
            $payload['analyzed_at'] = $now;
            $this->findings->saveCause($findingId, CauseResult::encode($payload), $now);

            return ($payload['status'] ?? '') === CauseResult::STATUS_ERROR ? 'error' : 'ok';
        } catch (ValidationException $e) {
            $this->findings->clearCause($findingId);
            throw $e;
        } catch (LimitReached | CircuitOpen | BudgetExceeded | NetworkException $e) {
            $this->findings->clearCause($findingId);
            throw new ValidationException('Die Untersuchung ist fehlgeschlagen: ' . $e->getMessage() . ' Die Meldung selbst ist davon nicht betroffen.');
        } catch (\Throwable $e) {
            $this->findings->clearCause($findingId);
            throw $e;
        } finally {
            $this->http->setDeadline(null);
        }
    }

    /** @throws BudgetExceeded|CircuitOpen|LimitReached|NetworkException|ValidationException */
    private function fetchOverpass(string $query): string
    {
        $response = $this->http->request(
            NetPolicy::OVERPASS,
            'overpass',
            'POST',
            $this->overpassUrl,
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Referer' => $this->publicReferer],
            'data=' . rawurlencode($query),
            20,
        );
        if ($response->status !== 200) {
            throw new NetworkException('Overpass HTTP ' . $response->status);
        }
        if (!AdiffParser::isUsableAdiff($response->body)) {
            throw new ValidationException('Overpass-Antwort ist unvollständig oder fehlerhaft.');
        }

        return $response->body;
    }
}