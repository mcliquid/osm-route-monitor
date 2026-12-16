<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Replaces the PHP stream wrappers for network protocols with a guard that throws.
 *
 * This blocks file_get_contents()/fopen() on URLs. cURL cannot be intercepted from PHP;
 * it is kept out of src/ by ArchitectureRulesTest (curl_* only in src/Net/HttpClient.php).
 */
final class NetworkGuard
{
    private const PROTOCOLS = ['http', 'https', 'ftp', 'ftps'];

    private static bool $installed = false;

    public static function install(): void
    {
        if (self::$installed) {
            return;
        }
        foreach (self::PROTOCOLS as $protocol) {
            if (in_array($protocol, stream_get_wrappers(), true)) {
                stream_wrapper_unregister($protocol);
            }
            stream_wrapper_register($protocol, NetworkGuardStream::class);
        }
        self::$installed = true;
    }
}
