<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Ops\HostingSmoke;
use PHPUnit\Framework\TestCase;

/** AUDIT-013: offline hosting smoke checks (no network). */
final class HostingSmokeTest extends TestCase
{
    public function testLocalSmokeChecksPassInRepository(): void
    {
        $root = dirname(__DIR__, 2);
        $results = HostingSmoke::runLocal($root);
        self::assertNotSame([], $results);
        foreach ($results as $row) {
            self::assertTrue($row['ok'], $row['label'] . ($row['detail'] !== '' ? ': ' . $row['detail'] : ''));
        }
    }
}