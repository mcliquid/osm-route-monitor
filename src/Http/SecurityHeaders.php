<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Security headers for every response (ARCHITECTURE section 9).
 */
final class SecurityHeaders
{
    public const CSP = "default-src 'self'; img-src 'self' data: https://tile.openstreetmap.org; "
        . "script-src 'self'; style-src 'self'; connect-src 'self' http://127.0.0.1:8111; "
        . "frame-ancestors 'none'; base-uri 'none'; form-action 'self'";

    private const DEFAULTS = [
        'Content-Security-Policy' => self::CSP,
        'X-Content-Type-Options' => 'nosniff',
        // The tile usage policy requires a Referer, so a stricter policy is not possible.
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Frame-Options' => 'DENY',
        'Cache-Control' => 'no-store',
    ];

    public function apply(Response $response): Response
    {
        foreach (self::DEFAULTS as $name => $value) {
            if ($response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
