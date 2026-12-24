<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\BoundingBox;
use App\Geo\LatLon;
use App\Net\HttpResponse;
use App\Net\LimitReached;
use App\Net\NetworkException;
use App\Routing\BRouterParser;
use App\Routing\ErrorClass;
use App\Routing\RoutingException;
use App\Routing\RoutingRequest;
use App\Support\Time;
use App\Tests\Support\Fixtures;
use App\Tests\Support\NetHarness;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * T-BR-01..06: BRouterProvider and BRouterParser against FakeHttpClient (no network).
 */
final class BRouterTest extends TestCase
{
    private const FIXTURE = 'brouter/palma_2pts.geojson';

    private function request(int $points = 2): RoutingRequest
    {
        $list = [
            new LatLon(39.569678, 2.650224),
            new LatLon(39.599549, 2.698175),
        ];
        if ($points > 2) {
            for ($i = 2; $i < $points; $i++) {
                $list[] = new LatLon(39.57 + $i * 0.01, 2.65 + $i * 0.01);
            }
        }

        return new RoutingRequest(array_slice($list, 0, $points), 'fastbike');
    }

    /** @return array<string,mixed> */
    private function fixtureData(): array
    {
        $data = json_decode(Fixtures::read(self::FIXTURE), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string,mixed> $data */
        return $data;
    }

    /** T-BR-01 */
    public function testParsesTheRealBRouterFixture(): void
    {
        $body = Fixtures::read(self::FIXTURE);
        $h = new NetHarness();
        $h->client->pushStatus(200, $body);

        $result = $h->brouter->route($this->request());

        self::assertCount(227, $result->geometry);
        self::assertEqualsWithDelta(39.569678, $result->geometry[0]->lat, 1e-9);
        self::assertEqualsWithDelta(2.650224, $result->geometry[0]->lon, 1e-9);
        self::assertEqualsWithDelta(39.599549, $result->geometry[226]->lat, 1e-9);
        self::assertSame(6644.0, $result->lengthM, 'length is track-length');
        self::assertSame('BRouter-1.7.11-beta', $result->engineVersion);
        self::assertSame(strlen($body), $result->responseBytes);

        $segments = $result->waySegments;
        self::assertNotEmpty($segments);
        self::assertSame(0.0, $segments[0]->fromM);
        self::assertSame(19.0, $segments[0]->toM);
        self::assertSame('reversedirection=yes highway=pedestrian surface=paving_stones', $segments[0]->waytags);
        self::assertEqualsWithDelta(6644.0, $segments[array_key_last($segments)]->toM, 0.5, 'segments cover the whole route');
        $previousTo = 0.0;
        foreach ($segments as $segment) {
            self::assertEqualsWithDelta($previousTo, $segment->fromM, 1e-9, 'segments are contiguous');
            self::assertGreaterThan($segment->fromM, $segment->toM);
            $previousTo = $segment->toM;
        }
        foreach ($segments as $index => $segment) {
            if ($index > 0) {
                self::assertNotSame($segments[$index - 1]->waytags, $segment->waytags, 'adjacent equal tags are merged');
            }
        }
    }

    /** T-BR-02 */
    public function testColumnOrderOfTheMessagesTableDoesNotMatter(): void
    {
        $data = $this->fixtureData();
        $expected = BRouterParser::parse(json_encode($data, JSON_THROW_ON_ERROR), 0, 0);

        /** @var list<list<string>> $messages */
        $messages = $data['features'][0]['properties']['messages']; // @phpstan-ignore-line
        $order = [12, 9, 3, 0, 11, 1, 10, 2, 8, 7, 6, 5, 4];
        $shuffled = [];
        foreach ($messages as $row) {
            $new = [];
            foreach ($order as $column) {
                $new[] = $row[$column];
            }
            $shuffled[] = $new;
        }
        $data['features'][0]['properties']['messages'] = $shuffled; // @phpstan-ignore-line
        $actual = BRouterParser::parse(json_encode($data, JSON_THROW_ON_ERROR), 0, 0);

        self::assertEquals($expected->waySegments, $actual->waySegments);
    }

    public function testCumulativeDistanceColumnIsDetected(): void
    {
        $messages = [
            ['Longitude', 'Latitude', 'Distance', 'WayTags'],
            ['1', '2', '100', 'highway=a'],
            ['1', '2', '250', 'highway=b'],
            ['1', '2', '400', 'highway=a'],
        ];
        $segments = BRouterParser::waySegments($messages, 400.0);

        self::assertCount(3, $segments);
        self::assertSame([0.0, 100.0], [$segments[0]->fromM, $segments[0]->toM]);
        self::assertSame([100.0, 250.0], [$segments[1]->fromM, $segments[1]->toM]);
        self::assertSame([250.0, 400.0], [$segments[2]->fromM, $segments[2]->toM]);
    }

    public function testMessagesWithoutRequiredColumnsYieldNoWaySegments(): void
    {
        self::assertSame([], BRouterParser::waySegments([['Longitude', 'Latitude'], ['1', '2']], 100.0));
        self::assertSame([], BRouterParser::waySegments([], 100.0));
    }

    /** T-BR-03 */
    public function testRequestUrl(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(200, '{"type":"FeatureCollection","features":[{"type":"Feature","geometry":{"type":"LineString",'
            . '"coordinates":[[2.600000,39.500000],[2.700000,39.600000],[-3.123457,-0.000000]]},'
            . '"properties":{"track-length":"1000","messages":[]}}]}');

        $h->brouter->route(new RoutingRequest(
            [new LatLon(39.5, 2.6), new LatLon(39.6, 2.7), new LatLon(-0.0000004, -3.1234567)],
            'fastbike',
        ));

        $request = $h->client->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertSame(
            'https://brouter.de/brouter?lonlats=2.600000,39.500000%7C2.700000,39.600000%7C-3.123457,-0.000000'
            . '&profile=fastbike&alternativeidx=0&format=geojson&timode=0',
            $request['url'],
        );
        self::assertSame(NetHarness::USER_AGENT, $request['headers']['User-Agent']);
    }

    public function testRequestUrlIsLocaleIndependentAndAppendsProfileParameters(): void
    {
        $previous = setlocale(LC_ALL, '0');
        setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE', 'German_Germany.1252', 'German');
        try {
            $h = new NetHarness();
            $url = $h->brouter->buildUrl(new RoutingRequest(
                [new LatLon(39.5, 2.6), new LatLon(39.6, 2.7)],
                'trekking',
                ['avoid unsafe' => '1,5'],
            ));
        } finally {
            setlocale(LC_ALL, $previous === false ? 'C' : $previous);
        }

        self::assertStringContainsString('lonlats=2.600000,39.500000%7C2.700000,39.600000', $url);
        self::assertStringEndsWith('&profile:avoid%20unsafe=1%2C5', $url);
    }

    public function testInvalidRequestsAreProgrammingErrors(): void
    {
        $h = new NetHarness();
        foreach ([$this->request(1), $this->request(16), new RoutingRequest($this->request()->points, 'bad profile&x=1')] as $request) {
            try {
                $h->brouter->buildUrl($request);
                self::fail('InvalidArgumentException expected');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $h->client->count());
            }
        }
        self::assertSame(15, $h->brouter->maxPointsPerRequest());
        self::assertSame('brouter', $h->brouter->name());
    }

    /**
     * @return array<string,array{int,string,array<string,string>,ErrorClass}>
     */
    public static function errorAnswers(): array
    {
        return [
            'not mapped' => [400, 'from-position not mapped in existing datafile /var/segments4/E0_N35.rd5', [], ErrorClass::ROUTING_FAILURE],
            'island' => [400, 'target island detected for section 0', [], ErrorClass::ROUTING_FAILURE],
            'no track' => [400, 'no track found at pass=1', [], ErrorClass::ROUTING_FAILURE],
            'no route' => [400, 'There is no route between these points', [], ErrorClass::ROUTING_FAILURE],
            'killed 400' => [400, 'operation killed by thread-priority-watchdog after 1500ms', [], ErrorClass::ENGINE_TIMEOUT],
            'killed 500' => [500, 'Operation Killed after 90000ms', [], ErrorClass::ENGINE_TIMEOUT],
            'timeout 500' => [500, 'Request timeout', [], ErrorClass::ENGINE_TIMEOUT],
            'island words in a 500 stay technical' => [500, 'island database corrupt', [], ErrorClass::HTTP_5XX],
            'plain 500' => [500, 'Internal Server Error', [], ErrorClass::HTTP_5XX],
            'bad gateway' => [502, '', [], ErrorClass::HTTP_5XX],
            'unknown 400' => [400, 'something unexpected', [], ErrorClass::HTTP_4XX_OTHER],
            'not found' => [404, 'no such page', [], ErrorClass::HTTP_4XX_OTHER],
            'rate limited' => [429, 'slow down', ['Retry-After' => '120'], ErrorClass::HTTP_429],
            'blocked' => [403, 'forbidden', [], ErrorClass::HTTP_403],
            'redirect' => [301, '', ['Location' => 'https://elsewhere.test/'], ErrorClass::INVALID_RESPONSE],
            'broken json' => [200, '{"type":"FeatureColl', [], ErrorClass::INVALID_RESPONSE],
            'not json' => [200, '<html>captive portal</html>', [], ErrorClass::INVALID_RESPONSE],
            'no features' => [200, '{"type":"FeatureCollection","features":[]}', [], ErrorClass::INVALID_RESPONSE],
            'empty feature' => [200, '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{},"geometry":{"type":"LineString","coordinates":[]}}]}', [], ErrorClass::INVALID_RESPONSE],
            'one coordinate' => [200, '{"features":[{"properties":{"track-length":"10"},"geometry":{"coordinates":[[2.6,39.5,1]]}}]}', [], ErrorClass::INVALID_RESPONSE],
            'zero length' => [200, '{"features":[{"properties":{"track-length":"0"},"geometry":{"coordinates":[[2.6,39.5,1],[2.7,39.6,1]]}}]}', [], ErrorClass::INVALID_RESPONSE],
            'missing length' => [200, '{"features":[{"properties":{},"geometry":{"coordinates":[[2.6,39.5,1],[2.7,39.6,1]]}}]}', [], ErrorClass::INVALID_RESPONSE],
            'coordinate out of range' => [200, '{"features":[{"properties":{"track-length":"10"},"geometry":{"coordinates":[[2.6,99.5,1],[2.7,39.6,1]]}}]}', [], ErrorClass::INVALID_RESPONSE],
        ];
    }

    /**
     * T-BR-04: every answer maps to its class of SPECIFICATION section 10.1; only ROUTING_FAILURE may ever
     * lead to a finding (T-FIND-13 builds on this).
     *
     * @param array<string,string> $headers
     */
    #[DataProvider('errorAnswers')]
    public function testErrorAnswersAreClassified(int $status, string $body, array $headers, ErrorClass $expected): void
    {
        $h = new NetHarness();
        $h->client->pushStatus($status, $body, $headers);

        try {
            $h->brouter->route($this->request());
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame($expected, $e->class);
            self::assertSame($expected === ErrorClass::ROUTING_FAILURE, $e->class->createsFinding());
            self::assertSame($expected !== ErrorClass::ROUTING_FAILURE, $e->class->isTransient());
            if ($status !== 200) {
                self::assertSame($status, $e->httpStatus);
            }
        }
    }

    public function testRateLimitAnswerCarriesRetryAfter(): void
    {
        $h = new NetHarness();
        $h->client->pushStatus(429, '', ['Retry-After' => '120']);

        try {
            $h->brouter->route($this->request());
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame(120, $e->retryAfterSeconds);
        }
    }

    public function testTransportAndPolicyErrorsAreWrapped(): void
    {
        $h = new NetHarness(['limits' => ['brouter_per_day' => 1]]);
        $h->client->push(new NetworkException('connection reset'));
        try {
            $h->brouter->route($this->request());
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame(ErrorClass::NETWORK, $e->class);
        }

        try {
            $h->brouter->route($this->request());
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame(ErrorClass::LIMIT_REACHED, $e->class);
            self::assertGreaterThan(0, $e->retryAfterSeconds);
            self::assertSame(1, $h->client->count());
        }

        $h2 = new NetHarness();
        $h2->client->pushStatus(403);
        try {
            $h2->brouter->route($this->request());
        } catch (RoutingException $e) {
            self::assertSame(ErrorClass::HTTP_403, $e->class);
        }
        try {
            $h2->brouter->route($this->request());
            self::fail('RoutingException expected');
        } catch (RoutingException $e) {
            self::assertSame(ErrorClass::CIRCUIT_OPEN, $e->class);
            self::assertTrue($h2->state->get('brouter')->manualBlock);
            self::assertSame(1, $h2->client->count());
        }
    }

    public function testClassifyUsesHeadersOfTheResponse(): void
    {
        $h = new NetHarness();
        $e = $h->brouter->classify(new HttpResponse(429, ['retry-after' => '30'], ''));

        self::assertSame(ErrorClass::HTTP_429, $e->class);
        self::assertSame(30, $e->retryAfterSeconds);
    }

    public function testDataVersionAndProfileHashAreDisabledInScopeReset(): void
    {
        $h = new NetHarness();
        $box = new BoundingBox(39.3, 2.3, 39.9, 3.1);
        self::assertNull($h->brouter->dataVersion($box));
        self::assertNull($h->brouter->profileHash('fastbike'));
        self::assertSame(0, $h->client->count());
    }

    public function testLimitReachedIsAvailableToCallersThatUsePoliteHttpDirectly(): void
    {
        $h = new NetHarness(['limits' => ['brouter_per_day' => 0]]);
        $this->expectException(LimitReached::class);
        $h->http->request('brouter', 'brouter', 'GET', 'https://brouter.test/api');
    }
}
