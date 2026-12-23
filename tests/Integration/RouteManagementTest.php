<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Haversine;
use App\Geo\Polyline;
use App\Gpx\GpxParser;
use App\Http\Response;
use App\Http\UploadedFile;
use App\Routes\GpxStorage;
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
        self::assertSame('gpx/' . $id . '/' . hash('sha256', $original) . '.gpx', $row['gpx_path']);
        self::assertSame('2027-01-15T12:00:00Z', $row['created_at']);
        self::assertCount(2, Polyline::decode((string) $row['gpx_geometry']), 'a straight line simplifies to its end points');
        $bbox = json_decode((string) $row['bbox'], true);
        self::assertIsArray($bbox);
        self::assertCount(4, $bbox);

        $stored = $app->tmp->path . '/' . $row['gpx_path'];
        self::assertFileExists($stored);
        self::assertSame($original, file_get_contents($stored), 'original bytes must stay untouched');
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

        $row = $app->db->fetchOne('SELECT gpx_original_name, gpx_path FROM routes WHERE id = ?', [$id]);
        self::assertNotNull($row);
        self::assertSame('evil.php', $row['gpx_original_name']);
        self::assertSame([hash('sha256', Fixtures::read('gpx/simple_line.gpx')) . '.gpx'], array_values(array_diff(scandir($app->tmp->path . '/gpx/' . $id) ?: [], ['.', '..'])));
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
        $app->db->execute("UPDATE routes SET status = 'active', last_check_at = '2027-01-12T12:00:00Z', next_check_at = '2027-01-26T12:00:00Z' WHERE id = ?", [$id]);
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
    public function testSoftDeleteRestoreAndPurgeWithNameConfirmation(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));
        $setId = DbFixtures::insertWaypointSet($app->db, $id);
        $runId = DbFixtures::insertRun($app->db, $id, $setId, 'routing');
        $app->db->execute("UPDATE routes SET status = 'active', next_check_at = '2027-01-20T00:00:00Z' WHERE id = ?", [$id]);

        // Soft delete cancels the active run and pauses the route.
        self::assertSame(303, $app->postWithCsrf('/routes/' . $id . '/delete')->status);
        $row = $app->db->fetchOne('SELECT status, deleted_at, next_check_at FROM routes WHERE id = ?', [$id]);
        self::assertSame(['status' => 'paused', 'deleted_at' => '2027-01-15T12:00:00Z', 'next_check_at' => null], $row);
        self::assertSame('cancelled', $app->db->fetchValue('SELECT status FROM check_runs WHERE id = ?', [$runId]));
        self::assertStringContainsString('Papierkorb', $app->request('GET', '/')->body);
        self::assertStringContainsString('Wiederherstellen', $app->request('GET', '/routes/' . $id)->body);

        // Editing or deleting twice is refused.
        $app->postWithCsrf('/routes/' . $id . '/rename', ['name' => 'X', 'description' => '', 'interval_days' => '7']);
        self::assertSame('Mallorca Testrunde', $app->db->fetchValue('SELECT name FROM routes WHERE id = ?', [$id]));

        // Restore: no reference yet, so back to draft.
        $app->postWithCsrf('/routes/' . $id . '/restore');
        self::assertSame(['status' => 'draft', 'deleted_at' => null], $app->db->fetchOne('SELECT status, deleted_at FROM routes WHERE id = ?', [$id]));

        // Purge is refused while the route is not in the trash.
        $app->postWithCsrf('/routes/' . $id . '/purge', ['confirm_name' => 'Mallorca Testrunde']);
        self::assertSame(1, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));

        $app->postWithCsrf('/routes/' . $id . '/delete');
        $app->postWithCsrf('/routes/' . $id . '/purge', ['confirm_name' => 'falscher Name']);
        self::assertSame(1, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertStringContainsString('stimmt nicht', $app->request('GET', '/routes/' . $id)->body);
        self::assertDirectoryExists($app->tmp->path . '/gpx/' . $id);

        $purged = $app->postWithCsrf('/routes/' . $id . '/purge', ['confirm_name' => ' Mallorca Testrunde ']);
        self::assertSame(303, $purged->status);
        self::assertSame('/', $purged->header('Location'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM waypoint_sets'), 'cascade');
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM check_runs'), 'cascade');
        self::assertDirectoryDoesNotExist($app->tmp->path . '/gpx/' . $id);
    }

    public function testPurgeWorksForRouteWithConfirmedReference(): void
    {
        $app = $this->loggedInApp();
        $id = $this->routeId($this->upload($app));
        $setId = DbFixtures::insertWaypointSet($app->db, $id);
        $referenceId = DbFixtures::insertReference($app->db, $id, $setId, 'confirmed', '2027-01-10T00:00:00Z');
        $app->db->execute('UPDATE routes SET current_reference_id = ? WHERE id = ?', [$referenceId, $id]);

        $app->postWithCsrf('/routes/' . $id . '/delete');
        $app->postWithCsrf('/routes/' . $id . '/restore');
        self::assertSame('paused', $app->db->fetchValue('SELECT status FROM routes WHERE id = ?', [$id]), 'a route with a reference comes back paused');

        $app->postWithCsrf('/routes/' . $id . '/delete');
        $app->postWithCsrf('/routes/' . $id . '/purge', ['confirm_name' => 'Mallorca Testrunde']);

        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM routes'));
        self::assertSame(0, $app->db->fetchValue('SELECT COUNT(*) FROM reference_routes'));
    }

    public function testUnknownRoutesGive404(): void
    {
        $app = $this->loggedInApp();

        self::assertSame(404, $app->request('GET', '/routes/999')->status);
        foreach (['rename', 'delete', 'restore', 'purge'] as $action) {
            self::assertSame(404, $app->postWithCsrf('/routes/999/' . $action, ['name' => 'x', 'interval_days' => '7'])->status, $action);
        }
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
        $setId = DbFixtures::insertWaypointSet($app->db, $id);
        $app->db->execute(
            "INSERT INTO reference_routes (route_id, waypoint_set_id, status, geometry, length_m, chunks, way_segments, waypoint_snaps,
                gpx_divergence, engine_version, profile, created_at, confirmed_at)
             VALUES (?, ?, 'confirmed', ?, 2000, '[]', '[]', '[]', '[]', 'BRouter-1.7', 'fastbike', '2027-01-10T00:00:00Z', '2027-01-10T00:00:00Z')",
            [$id, $setId, Polyline::encode($line)],
        );
        $app->db->execute('UPDATE routes SET current_reference_id = ? WHERE id = ?', [$app->db->lastInsertId(), $id]);
        $app->db->execute(
            "INSERT INTO check_runs (route_id, waypoint_set_id, trigger, status, queued_at, geometry, summary)
             VALUES (?, ?, 'scheduled', 'completed', '2027-01-12T00:00:00Z', ?, ?)",
            [$id, $setId, Polyline::encode(array_slice($line, 0, 11)), '{"partial":false,"coverage_complete":true}'],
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

    public function testStorageRefusesUnsafeInput(): void
    {
        $tmp = new TempDir();
        try {
            $storage = new GpxStorage($tmp->path);
            $sha = hash('sha256', 'abc');

            self::assertSame('gpx/5/' . $sha . '.gpx', $storage->store(5, $sha, 'abc'));
            self::assertSame('abc', $storage->read('gpx/5/' . $sha . '.gpx'));
            self::assertNull($storage->read('gpx/5/../../config/config.php'));
            self::assertNull($storage->read('../secret'));
            self::assertNull($storage->read('gpx/5/evil.php'));
            self::assertNull($storage->read('gpx/6/' . $sha . '.gpx'));

            foreach ([[0, $sha, 'abc'], [5, 'not-a-hash', 'abc'], [5, $sha, 'different content']] as [$routeId, $hash, $content]) {
                try {
                    $storage->store($routeId, $hash, $content);
                    self::fail('invalid arguments must be refused');
                } catch (\InvalidArgumentException) {
                    self::assertTrue(true);
                }
            }
            $storage->deleteRoute(5);
            self::assertDirectoryDoesNotExist($tmp->path . '/gpx/5');
            $storage->deleteRoute(5);
        } finally {
            $tmp->remove();
        }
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
