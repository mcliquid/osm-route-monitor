<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Haversine;
use App\Geo\Polyline;
use App\Gpx\GpxParser;
use App\Http\Response;
use App\Http\UploadedFile;
use App\Tests\Support\Fixtures;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\TempDir;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

final class RouteManagementTest extends TestCase
{
    /** @param array<string,string> $overrides */
    private function upload(TestApp $app, string $fixture = 'gpx/simple_line.gpx', array $overrides = [], ?string $clientName = null, ?UploadedFile $file = null): Response
    {
        $post = $overrides + ['name' => 'Mallorca Testrunde', 'description' => 'Eine Beschreibung', 'profile' => 'fastbike', 'interval_days' => '7'];
        $file ??= UploadedFile::fromString($clientName ?? basename($fixture), Fixtures::read($fixture));

        return $app->postFilesWithCsrf('/routes', $post, ['gpx' => $file]);
    }

    private function loggedInApp(): TestApp
    {
        $app = new TestApp();
        $app->login();

        return $app;
    }

    private function routeId(Response $created): int
    {
        self::assertSame(303, $created->status);
        self::assertSame(1, preg_match('#^/routes/(\d+)$#', (string) $created->header('Location'), $m), (string) $created->header('Location'));

        return (int) $m[1];
    }

    /** T-ROUTE-01 */
    public function testValidUploadCreatesDraftAndStoresOriginalBytes(): void
    {
        $app = $this->loggedInApp();
        $original = Fixtures::read('gpx/simple_line.gpx');

        $id = $this->routeId($this->upload($app));

        $row = $app->db->fetchOne('SELECT * FROM routes WHERE id = ?', [$id]);
        self::assertNotNull($row);
        self::assertSame('draft', $row['status']);
        self::assertSame('Mallorca Testrunde', $row['name']);
        self::assertSame('fastbike', $row['profile']);
        self::assertSame(7, $row['check_interval_days']);
        self::assertNull($row['next_check_at']);
        self::assertSame(0, $row['is_loop']);
        self::assertEqualsWithDelta(3000.0, (float) $row['gpx_length_m'], 5.0);
        self::assertSame(hash('sha256', $original), $row['gpx_sha256']);
        self::assertSame($original, $row['gpx_original']);
        self::assertSame('2027-01-15T12:00:00Z', $row['created_at']);
        self::assertCount(2, Polyline::decode((string) $row['gpx_geometry']), 'a straight line simplifies to its end points');
        $bbox = json_decode((string) $row['bbox'], true);
        self::assertIsArray($bbox);
        self::assertCount(4, $bbox);

        self::assertSame($original, $app->routes()->readGpxOriginal($id), 'original bytes must stay in the database');
    }

    public function testDetailPageShowsMapContainerAndOverviewListsRoute(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));

        $detail = $app->request('GET', '/routes/' . $id);
        self::assertSame(200, $detail->status);
        self::assertStringContainsString('Mallorca Testrunde', $detail->body);
        self::assertStringContainsString('id="route-map"', $detail->body);
        self::assertStringContainsString('/assets/vendor/leaflet/leaflet.js', $detail->body);
        self::assertStringContainsString('Die Route wurde angelegt', $detail->body, 'flash message after the redirect');
        self::assertStringNotContainsString('Die Route wurde angelegt', $app->request('GET', '/routes/' . $id)->body, 'flash is shown once');
        self::assertStringContainsString('/download/routes/' . $id . '/original.gpx', $detail->body);
        self::assertStringNotContainsString('reference.gpx', $detail->body);

        $overview = $app->request('GET', '/');
        self::assertStringContainsString('Mallorca Testrunde', $overview->body);
        self::assertStringContainsString('3,0 km', $overview->body);
    }

    public function testGapWarningIsShownAfterUpload(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app, 'gpx/multi_segment_gap.gpx'));

        self::assertStringContainsString('Lücke von 800 m', $app->request('GET', '/routes/' . $id)->body);
    }

    /** T-ROUTE-02 */
    public function testClientFileNameIsNeverUsedAsPath(): void
    {
        $app = $this->loggedInApp();

        $id = $this->routeId($this->upload($app, clientName: '../../evil.php'));

        $row = $app->db->fetchOne('SELECT gpx_original_name, gpx_sha256 FROM routes WHERE id = ?', [$id]);
        self::assertNotNull($row);
        self::assertSame('evil.php', $row['gpx_original_name']);
        self::assertSame(hash('sha256', Fixtures::read('gpx/simple_line.gpx')), $row['gpx_sha256']);
        self::assertFileDoesNotExist($app->tmp->path . '/evil.php');
        self::assertFileDoesNotExist(dirname($app->tmp->path) . '/evil.php');
        self::assertFileDoesNotExist($app->tmp->path . '/gpx/evil.php');
    }

    public function testNamesAreEscapedInOutput(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app, overrides: ['name' => '<script>alert(1)</script>', 'description' => '<img src=x onerror=alert(1)>']));

        foreach (['/', '/routes/' . $id] as $path) {
            $body = $app->request('GET', $path)->body;
            self::assertStringNotContainsString('<script>alert(1)</script>', $body);
            self::assertStringNotContainsString('<img src=x', $body);
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        }
    }

    /** T-GPX-04 via the form: first error wins, German message, status 422, nothing stored. */
    public function testInvalidUploadsAreRejectedWithoutSideEffects(): void
    {
        $app = $this->loggedInApp();
        $cases = [
            'DOCTYPE' => [$this->upload($app, 'gpx/xxe.gpx'), 'DOCTYPE'],
            'billion laughs' => [$this->upload($app, 'gpx/billion_laughs.gpx'), 'DOCTYPE'],
            'not gpx' => [$this->upload($app, 'gpx/not_gpx.xml'), 'keine GPX-Datei'],
            'empty' => [$this->upload($app, 'gpx/empty.gpx'), 'leer'],
            'bad coordinates' => [$this->upload($app, 'gpx/bad_coords.gpx'), 'Ungültige Koordinaten bei Punkt 4'],
            'bad profile' => [$this->upload($app, overrides: ['profile' => '../../etc/passwd']), 'Profil'],
            'interval too small' => [$this->upload($app, overrides: ['interval_days' => '1']), 'zwischen 2 und 60'],
            'interval not numeric' => [$this->upload($app, overrides: ['interval_days' => 'abc']), 'ganze Zahl'],
            'empty name' => [$this->upload($app, overrides: ['name' => '   ']), 'Name'],
            'long name' => [$this->upload($app, overrides: ['name' => str_repeat('x', 121)]), 'Name'],
            'control char in name' => [$this->upload($app, overrides: ['name' => "a\r\nBcc: x"]), 'ungültige Zeichen'],
        ];

        foreach ($cases as $label => [$response, $message]) {
            self::assertSame(422, $response->status, $label);
            self::assertStringContainsString($message, $response->body, $label);
        }
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertDirectoryDoesNotExist($app->tmp->path . '/gpx');
    }

    public function testUploadErrorCodesAndMissingFile(): void
    {
        $app = $this->loggedInApp();

        $none = $app->postFilesWithCsrf('/routes', ['name' => 'x', 'profile' => 'fastbike', 'interval_days' => '7'], []);
        self::assertSame(422, $none->status);
        self::assertStringContainsString('Bitte eine GPX-Datei auswählen', $none->body);

        $tooBig = $this->upload($app, file: UploadedFile::fromString('a.gpx', '', UPLOAD_ERR_INI_SIZE));
        self::assertStringContainsString('größer als vom Server erlaubt', $tooBig->body);

        $partial = $this->upload($app, file: UploadedFile::fromString('a.gpx', '', UPLOAD_ERR_PARTIAL));
        self::assertStringContainsString('teilweise hochgeladen', $partial->body);

        $other = $this->upload($app, file: UploadedFile::fromString('a.gpx', '', UPLOAD_ERR_CANT_WRITE));
        self::assertStringContainsString('Fehlercode', $other->body);
    }

    public function testFileSizeLimitComesFromConfig(): void
    {
        $app = new TestApp(['gpx' => ['max_bytes' => 2000]]);
        $app->login();

        $response = $this->upload($app);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('größer als erlaubt', $response->body);
    }

    public function testFormKeepsEnteredValuesOnError(): void
    {
        $app = $this->loggedInApp();

        $response = $this->upload($app, 'gpx/xxe.gpx', ['name' => 'Meine "Runde"', 'interval_days' => '14']);

        self::assertStringContainsString('value="Meine &quot;Runde&quot;"', $response->body);
        self::assertStringContainsString('value="14"', $response->body);
        self::assertStringContainsString('enctype="multipart/form-data"', $response->body);
    }

    /** T-ROUTE-03 */
    public function testRenameAndIntervalChange(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));

        $draft = $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => '  Neuer Name ', 'description' => 'Neu', 'interval_days' => '14']);
        self::assertSame(303, $draft->status);
        $row = $app->db->fetchOne('SELECT name, description, check_interval_days, next_check_at FROM routes WHERE id = ?', [$id]);
        self::assertSame(['name' => 'Neuer Name', 'description' => 'Neu', 'check_interval_days' => 14, 'next_check_at' => null], $row);

        // Active route, last check 3 days ago: next check = last + 20 days.
        $app->db->execute("UPDATE routes SET status = 'active', last_ok_at = '2027-01-12T12:00:00Z', next_check_at = '2027-01-26T12:00:00Z' WHERE id = ?", [$id]);
        $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => 'Neuer Name', 'description' => '', 'interval_days' => '20']);
        self::assertSame('2027-02-01T12:00:00Z', $app->db->fetchValue('SELECT next_check_at FROM routes WHERE id = ?', [$id]));

        // Shorter interval already in the past: never earlier than now + 1 h.
        $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => 'Neuer Name', 'description' => '', 'interval_days' => '2']);
        self::assertSame('2027-01-15T13:00:00Z', $app->db->fetchValue('SELECT next_check_at FROM routes WHERE id = ?', [$id]));

        // Unchanged interval leaves the schedule alone.
        $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => 'Anderer Name', 'description' => '', 'interval_days' => '2']);
        self::assertSame('2027-01-15T13:00:00Z', $app->db->fetchValue('SELECT next_check_at FROM routes WHERE id = ?', [$id]));
    }

    public function testRenameRejectsInvalidValuesAndShowsError(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));

        $response = $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => '', 'description' => '', 'interval_days' => '7']);

        self::assertSame(303, $response->status);
        self::assertStringContainsString('Der Name muss zwischen 1 und 120 Zeichen lang sein.', $app->request('GET', '/routes/' . $id)->body);
        self::assertSame('Mallorca Testrunde', $app->db->fetchValue('SELECT name FROM routes WHERE id = ?', [$id]));
    }

    /** T-ROUTE-04 */
    public function testPermanentDeleteWithNameConfirmation(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));
        $runId = DbFixtures::insertRun($app->db, $id, '[]', 'setup', 'setup', 'running');
        $app->db->execute("UPDATE routes SET status = 'active', next_check_at = '2027-01-20T00:00:00Z' WHERE id = ?", [$id]);

        self::assertSame(303, $app->postWithCsrf('/routes/' . $id . '/delete', ['confirm_name' => 'falscher Name'])->status);
        self::assertSame(1, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame('running', $app->db->fetchValue('SELECT status FROM runs WHERE id = ?', [$runId]));

        $deleted = $app->postWithCsrf('/routes/' . $id . '/delete', ['confirm_name' => ' Mallorca Testrunde ']);
        self::assertSame(303, $deleted->status);
        self::assertSame('/', $deleted->header('Location'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM runs'), 'cascade');
    }

    public function testPermanentDeleteWorksForRouteWithConfirmedReference(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));
        $referenceId = DbFixtures::insertReference($app->db, $id, '[]', 'confirmed', '2027-01-10T00:00:00Z');
        $app->db->execute('UPDATE routes SET reference_id = ? WHERE id = ?', [$referenceId, $id]);

        $app->postWithCsrf('/routes/' . $id . '/delete', ['confirm_name' => 'Mallorca Testrunde']);

        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM reference_routes'));
    }

    public function testUnknownRoutesGive404(): void
    {
        $app = $this->loggedInApp();

        self::assertSame(404, $app->request('GET', '/routes/999')->status);
        self::assertSame(404, $app->postWithCsrf('/routes/999/rename', ['name' => 'x', 'interval_days' => '7'])->status);
        self::assertSame(404, $app->postWithCsrf('/routes/999/delete', ['confirm_name' => 'x'])->status);
        self::assertSame(404, $app->request('GET', '/download/routes/999/original.gpx')->status);
    }

    /** T-ROUTE-05 */
    public function testDownloads(): void
    {
        $app = $this->loggedInApp();
        $original = Fixtures::read('gpx/simple_line.gpx');
        $id = $this->routeId($this->upload($app, overrides: ['name' => 'Täglich Ö/Ü']));

        $download = $app->request('GET', '/download/routes/' . $id . '/original.gpx');
        self::assertSame(200, $download->status);
        self::assertSame($original, $download->body, 'byte-identical');
        self::assertSame('application/gpx+xml; charset=UTF-8', $download->header('Content-Type'));
        self::assertStringStartsWith('attachment; filename="', (string) $download->header('Content-Disposition'));
        self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/', (string) $download->header('Content-Disposition'));

        self::assertSame(404, $app->request('GET', '/download/routes/' . $id . '/reference.gpx')->status);
        self::assertSame(404, $app->request('GET', '/download/routes/' . $id . '/current.gpx')->status);
        self::assertSame(404, $app->request('GET', '/download/routes/' . $id . '/whatever.gpx')->status);

        $line = GeoFactory::line(2000.0, 100.0);
        $waypoints = '[]';
        $refId = DbFixtures::insertReference($app->db, $id, $waypoints, 'candidate', null);
        $app->db->execute(
            'UPDATE reference_routes SET geometry = ?, status = ?, confirmed_at = ? WHERE id = ?',
            [Polyline::encode($line), 'confirmed', '2027-01-10T00:00:00Z', $refId],
        );
        $app->db->execute('UPDATE routes SET reference_id = ?, status = ? WHERE id = ?', [$refId, 'active', $id]);
        $currentGeom = Polyline::encode(array_slice($line, 0, 11));
        $summary = json_encode(['partial' => false, 'coverage_complete' => true, 'geometry' => $currentGeom], JSON_THROW_ON_ERROR);
        $app->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, waypoints, trigger, status, queued_at, finished_at, summary)
             VALUES (?, ?, 'check', ?, 'scheduled', 'completed', '2027-01-12T00:00:00Z', '2027-01-12T01:00:00Z', ?)",
            [$id, $refId, $waypoints, $summary],
        );

        $reference = $app->request('GET', '/download/routes/' . $id . '/reference.gpx');
        self::assertSame(200, $reference->status);
        $points = (new GpxParser())->parse($reference->body)->points();
        self::assertCount(21, $points);
        self::assertEqualsWithDelta(2000.0, Haversine::length($points), 0.5);
        self::assertStringContainsString('Referenz', $reference->body);

        $current = $app->request('GET', '/download/routes/' . $id . '/current.gpx');
        self::assertSame(200, $current->status);
        self::assertCount(11, (new GpxParser())->parse($current->body)->points());
        self::assertStringContainsString('/download/routes/' . $id . '/reference.gpx', $app->request('GET', '/routes/' . $id)->body);
    }

    /** T-ROUTE-06: run and route detail pages render without removed RunRecord fields. */
    public function testRunAndRouteDetailPagesRender(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app, overrides: ['name' => 'Detail-Test']));
        $waypoints = '[]';

        $app->db->execute(
            "INSERT INTO runs (route_id, kind, trigger, waypoints, status, chunks_total, chunks_done, queued_at, started_at, summary)
             VALUES (?, 'setup', 'setup', ?, 'running', 7, 0, '2027-01-15T10:00:00Z', '2027-01-15T10:01:00Z', ?)",
            [$id, $waypoints, json_encode(['phase' => 'route', 'mode' => 'auto'], JSON_THROW_ON_ERROR)],
        );
        $setupRunId = (int) $app->db->lastInsertId();

        $refId = DbFixtures::insertReference($app->db, $id, $waypoints, 'confirmed', '2027-01-10T00:00:00Z');
        $completedSummary = json_encode(['length_m' => 312000.5, 'geometry' => Polyline::encode(GeoFactory::line(2000.0))], JSON_THROW_ON_ERROR);
        $app->db->execute(
            "INSERT INTO runs (route_id, reference_id, kind, trigger, waypoints, status, chunks_total, chunks_done,
             engine_version, outcome, queued_at, finished_at, summary)
             VALUES (?, ?, 'check', 'scheduled', ?, 'completed', 3, 3, 'BRouter-test', 'clean', '2027-01-12T00:00:00Z', '2027-01-12T01:00:00Z', ?)",
            [$id, $refId, $waypoints, $completedSummary],
        );
        $checkRunId = (int) $app->db->fetchValue("SELECT id FROM runs WHERE route_id = ? AND kind = 'check' LIMIT 1", [$id]);

        $routePage = $app->request('GET', '/routes/' . $id);
        self::assertSame(200, $routePage->status);
        self::assertStringContainsString('Läufe', $routePage->body);
        self::assertStringNotContainsString('Datenstand', $routePage->body);
        self::assertStringContainsString('/runs/' . $setupRunId, $routePage->body);

        $setupPage = $app->request('GET', '/runs/' . $setupRunId);
        self::assertSame(200, $setupPage->status);
        self::assertStringContainsString('0/7', $setupPage->body);
        self::assertStringContainsString('Länge', $setupPage->body);
        self::assertStringNotContainsString('Datenstand', $setupPage->body);

        $checkPage = $app->request('GET', '/runs/' . $checkRunId);
        self::assertSame(200, $checkPage->status);
        self::assertStringContainsString('312', $checkPage->body);
        self::assertStringNotContainsString('Datenstand', $checkPage->body);
    }

    public function testNewFormIsRenderedWithCsrfAndDefaults(): void
    {
        $app = $this->loggedInApp();

        $page = $app->request('GET', '/routes/new');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('name="_csrf"', $page->body);
        self::assertStringContainsString('type="file"', $page->body);
        self::assertStringContainsString('value="7"', $page->body);
        self::assertStringContainsString('<option value="fastbike" selected>', $page->body);
        self::assertStringContainsString('maximal 15 MB', $page->body);
    }

    public function testUploadedFileContentIsCapped(): void
    {
        $file = UploadedFile::fromString('a.gpx', str_repeat('a', 100));

        self::assertSame(11, strlen($file->content(10)), 'max + 1 bytes so oversize is detectable');
        self::assertFalse(UploadedFile::fromString('a.gpx', 'abc', UPLOAD_ERR_NO_FILE)->isOk());
        self::assertTrue($file->isOk());
    }

    public function testRoutePagesRequireLogin(): void
    {
        $app = new TestApp();

        foreach (['/routes/new', '/routes/1', '/download/routes/1/original.gpx'] as $path) {
            $response = $app->request('GET', $path);
            self::assertSame(303, $response->status, $path);
            self::assertSame('/login', $response->header('Location'));
        }
    }
}
