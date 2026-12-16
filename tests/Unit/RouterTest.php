<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\App\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $router = new Router();
        $handler = static fn () => null;
        $router->get('/', $handler);
        $router->get('/routes/{id}', $handler);
        $router->post('/routes/{id}/delete', $handler);
        $router->get('/download/routes/{id}/{kind}.gpx', $handler);

        return $router;
    }

    public function testMatchesStaticAndParameterisedPaths(): void
    {
        $router = $this->router();

        self::assertTrue($router->match('GET', '/')->isFound());
        self::assertSame(['id' => '42'], $router->match('GET', '/routes/42')->params);
        self::assertSame(['id' => '7', 'kind' => 'reference'], $router->match('GET', '/download/routes/7/reference.gpx')->params);
    }

    public function testIdPlaceholderMatchesDigitsOnly(): void
    {
        self::assertFalse($this->router()->match('GET', '/routes/abc')->isFound());
        self::assertFalse($this->router()->match('GET', '/routes/1x')->isFound());
    }

    public function testWrongMethodYieldsAllowedMethods(): void
    {
        $match = $this->router()->match('GET', '/routes/1/delete');

        self::assertFalse($match->isFound());
        self::assertTrue($match->isMethodNotAllowed());
        self::assertSame(['POST'], $match->allowedMethods);
    }

    public function testUnknownPathIsNotFoundAndNotMethodNotAllowed(): void
    {
        $match = $this->router()->match('GET', '/nope');

        self::assertFalse($match->isFound());
        self::assertFalse($match->isMethodNotAllowed());
    }

    public function testPatternsAreQuotedAndAnchored(): void
    {
        $router = new Router();
        $router->get('/a.b', static fn () => null);

        self::assertTrue($router->match('GET', '/a.b')->isFound());
        self::assertFalse($router->match('GET', '/aXb')->isFound());
        self::assertFalse($router->match('GET', '/a.b/extra')->isFound());
    }

    public function testPatternMustStartWithSlash(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Router())->get('login', static fn () => null);
    }
}
