<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Geo\Polyline;
use App\Net\AlertSink;
use App\Net\CurlHttpClient;
use App\Net\HttpClient;
use App\Net\NullAlertSink;
use App\Net\PoliteHttp;
use App\Routing\BRouterProvider;
use App\Routing\FakeRoutingProvider;
use App\Routing\RoutingProvider;
use App\Tests\Support\GeoFactory;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * The step-4 services are wired in the container and nothing in them touches the network on construction.
 */
final class NetWiringTest extends TestCase
{
    public function testServicesAreWiredLazilyWithTheProductionDefaults(): void
    {
        $app = new TestApp();
        $c = $app->container;

        // TestApp replaces HttpClient/AlertSink with fakes so tests never touch the network.
        self::assertInstanceOf(\App\Tests\Support\FakeHttpClient::class, $c->get(HttpClient::class));
        self::assertInstanceOf(\App\Tests\Support\RecordingAlertSink::class, $c->get(AlertSink::class));
        self::assertInstanceOf(PoliteHttp::class, $c->get(PoliteHttp::class));
        self::assertTrue($c->has(\App\Notify\Notifier::class));

        $provider = $c->get(RoutingProvider::class);
        self::assertInstanceOf(BRouterProvider::class, $provider);
        self::assertSame('brouter', $provider->name());
        self::assertSame(15, $provider->maxPointsPerRequest());
    }

    public function testFakeProviderIsLoadedFromTheScenarioFileInDevMode(): void
    {
        $app = new TestApp(['app' => ['env' => 'dev'], 'routing' => ['provider' => 'fake']]);
        file_put_contents(
            $app->tmp->path . '/fake_scenario.json',
            json_encode(['base' => Polyline::encode(GeoFactory::line(2000.0))], JSON_THROW_ON_ERROR),
        );

        $provider = $app->container->get(RoutingProvider::class);

        self::assertInstanceOf(FakeRoutingProvider::class, $provider);
        self::assertSame('fake', $provider->name());
    }

    public function testFakeProviderIsRejectedInProductionMode(): void
    {
        $this->expectException(\App\App\ConfigException::class);
        new TestApp(['routing' => ['provider' => 'fake']]);
    }
}
