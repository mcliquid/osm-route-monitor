<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Net\Backoff;
use App\Net\CurlHttpClient;
use App\Net\NetworkException;
use App\Net\RetryAfter;
use App\Support\FrozenClock;
use App\Support\SeededRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetUnitTest extends TestCase
{
    public function testBackoffFollowsTheSpecificationFormula(): void
    {
        $backoff = new Backoff(60, 21600, new SeededRandom(1));
        $expectations = [1 => 60, 2 => 120, 3 => 240, 4 => 480, 10 => 21600, 40 => 21600, 1000 => 21600];

        foreach ($expectations as $attempt => $nominal) {
            for ($i = 0; $i < 50; $i++) {
                $delay = $backoff->delaySeconds($attempt);
                self::assertGreaterThanOrEqual((int) floor($nominal * 0.8), $delay, "attempt {$attempt}");
                self::assertLessThanOrEqual((int) ceil($nominal * 1.2), $delay, "attempt {$attempt}");
            }
        }
        self::assertGreaterThanOrEqual(1, $backoff->delaySeconds(0));
    }

    public function testRetryAfterParsing(): void
    {
        $now = (new FrozenClock('2027-01-15T12:00:00Z'))->now();

        self::assertSame(120, RetryAfter::seconds('120', $now, 86400));
        self::assertSame(86400, RetryAfter::seconds('99999999', $now, 86400));
        self::assertSame(300, RetryAfter::seconds('Fri, 15 Jan 2027 12:05:00 GMT', $now, 86400));
        self::assertSame(0, RetryAfter::seconds('Fri, 15 Jan 2027 11:00:00 GMT', $now, 86400));
        self::assertNull(RetryAfter::seconds(null, $now, 86400));
        self::assertNull(RetryAfter::seconds('', $now, 86400));
        self::assertNull(RetryAfter::seconds('soon', $now, 86400));
        self::assertNull(RetryAfter::seconds('-5', $now, 86400));
    }

    /** T-SEC-12 */
    public function testCurlOptionsAllowOnlyHttpsAndNeverFollowRedirects(): void
    {
        $options = CurlHttpClient::buildOptions('GET', 'https://brouter.de/brouter?x=1', ['User-Agent' => 'ua'], null, 30, false);

        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertSame(0, $options[CURLOPT_MAXREDIRS]);
        self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(30, $options[CURLOPT_TIMEOUT]);
        self::assertSame(['User-Agent: ua'], $options[CURLOPT_HTTPHEADER]);
    }

    public function testCurlOptionsForHeadAndPost(): void
    {
        $head = CurlHttpClient::buildOptions('HEAD', 'https://brouter.de/x', [], null, 15, false);
        self::assertTrue($head[CURLOPT_NOBODY]);

        $post = CurlHttpClient::buildOptions('POST', 'https://overpass.test/api', [], 'data=1', 60, false);
        self::assertTrue($post[CURLOPT_POST]);
        self::assertSame('data=1', $post[CURLOPT_POSTFIELDS]);
    }

    public function testPlainHttpIsRejectedUnlessExplicitlyAllowed(): void
    {
        $options = CurlHttpClient::buildOptions('GET', 'http://localhost:17777/x', [], null, 5, true);
        self::assertSame(CURLPROTO_HTTPS | CURLPROTO_HTTP, $options[CURLOPT_PROTOCOLS]);
        self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS], 'a redirect can never downgrade to http');

        $this->expectException(NetworkException::class);
        CurlHttpClient::buildOptions('GET', 'http://example.test/x', [], null, 5, false);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function rejectedRequests(): array
    {
        return [
            'file scheme' => ['GET', 'file:///etc/passwd'],
            'ftp scheme' => ['GET', 'ftp://example.test/x'],
            'no scheme' => ['GET', 'example.test/x'],
            'no host' => ['GET', 'https:///x'],
            'delete' => ['DELETE', 'https://example.test/x'],
            'put' => ['PUT', 'https://example.test/x'],
        ];
    }

    #[DataProvider('rejectedRequests')]
    public function testDisallowedRequestsFailBeforeAnyNetworkAccess(string $method, string $url): void
    {
        $this->expectException(NetworkException::class);
        CurlHttpClient::buildOptions($method, $url, [], null, 5, false);
    }

    public function testHeaderInjectionIsRejected(): void
    {
        $this->expectException(NetworkException::class);
        CurlHttpClient::buildOptions('GET', 'https://example.test/', ['X-A' => "b\r\nX-Evil: 1"], null, 5, false);
    }

    public function testCurlClientCanBeAutoloadedFromTheSharedFile(): void
    {
        self::assertTrue(class_exists(CurlHttpClient::class));
    }
}
