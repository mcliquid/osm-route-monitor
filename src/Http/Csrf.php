<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\Random;

/**
 * Synchronizer token per session. Required on every POST (form field "_csrf" or header "X-CSRF-Token").
 */
final class Csrf
{
    public const FIELD = '_csrf';
    public const HEADER = 'X-CSRF-Token';
    private const KEY = '_csrf_token';

    public function __construct(private readonly Session $session, private readonly Random $random)
    {
    }

    public function token(): string
    {
        $token = $this->session->get(self::KEY);
        if (!is_string($token) || $token === '') {
            $token = bin2hex($this->random->bytes(32));
            $this->session->set(self::KEY, $token);
        }

        return $token;
    }

    /** Replace the token (after login/logout). */
    public function rotate(): void
    {
        $this->session->remove(self::KEY);
    }

    public function verify(Request $request): bool
    {
        $expected = $this->session->get(self::KEY);
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        $given = $request->postString(self::FIELD) ?? $request->header(self::HEADER);

        return $given !== null && $given !== '' && hash_equals($expected, $given);
    }
}
