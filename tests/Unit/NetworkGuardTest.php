<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetworkGuardTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function urls(): array
    {
        return [
            'http' => ['http://127.0.0.1:9/'],
            'https' => ['https://example.invalid/'],
            'ftp' => ['ftp://example.invalid/file'],
        ];
    }

    #[DataProvider('urls')]
    public function testStreamAccessToNetworkUrlsThrows(string $url): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Network access is forbidden in tests');

        file_get_contents($url);
    }

    public function testFopenToNetworkUrlThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        fopen('https://example.invalid/', 'rb');
    }

    public function testLocalFilesAreStillReadable(): void
    {
        self::assertNotSame('', (string) file_get_contents(__FILE__));
    }
}
