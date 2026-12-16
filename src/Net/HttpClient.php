<?php

declare(strict_types=1);

namespace App\Net;

/**
 * The only place in the code base that talks HTTP (AGENTS.md hard rule 3).
 *
 * Everything outside src/Net must go through PoliteHttp, which wraps an implementation of this interface.
 * CurlHttpClient lives in this file on purpose, so that the whole curl surface is in a single file;
 * bootstrap.php maps the class name to this file for the autoloader.
 */
interface HttpClient
{
    /**
     * @param array<string,string> $headers
     * @throws NetworkException on transport errors (DNS, connect, TLS, timeout, oversized body)
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeoutS = 30,
    ): HttpResponse;
}

/**
 * HTTP client based on ext-curl: strictly sequential (one easy handle per request, never a multi handle),
 * HTTPS only (HTTP only when explicitly allowed for local development), no redirects, bounded body size.
 */
final class CurlHttpClient implements HttpClient
{
    private const ALLOWED_METHODS = ['GET', 'HEAD', 'POST'];

    public function __construct(
        private readonly bool $allowHttp = false,
        private readonly int $maxBodyBytes = 83886080,
    ) {
    }

    /**
     * Build the curl options for one request. Pure function (no I/O) so that tests can assert the
     * security relevant settings (T-SEC-12) without touching the network.
     *
     * @param array<string,string> $headers
     * @return array<int,mixed>
     * @throws NetworkException for a disallowed method or URL scheme
     */
    public static function buildOptions(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutS,
        bool $allowHttp,
    ): array {
        $method = strtoupper($method);
        if (!in_array($method, self::ALLOWED_METHODS, true)) {
            throw new NetworkException('HTTP method not allowed: ' . $method);
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && !($allowHttp && $scheme === 'http')) {
            throw new NetworkException('Only https URLs are allowed.');
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new NetworkException('URL without host.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                throw new NetworkException('Header injection attempt.');
            }
            $lines[] = $name . ': ' . $value;
        }

        $protocols = $allowHttp ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeoutS)),
            CURLOPT_TIMEOUT => max(1, $timeoutS),
            CURLOPT_ENCODING => '',
            CURLOPT_RETURNTRANSFER => true,
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }

        return $options;
    }

    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeoutS = 30,
    ): HttpResponse {
        $options = self::buildOptions($method, $url, $headers, $body, $timeoutS, $this->allowHttp);

        /** @var array<string,string> $responseHeaders */
        $responseHeaders = [];
        $content = '';
        $received = 0;
        $limit = $this->maxBodyBytes;
        $tooLarge = false;

        $options[CURLOPT_RETURNTRANSFER] = false;
        $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            if (str_starts_with($line, 'HTTP/')) {
                // A new status line starts a new response block (e.g. after "100 Continue").
                $responseHeaders = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }

            return $length;
        };
        $options[CURLOPT_WRITEFUNCTION] = static function ($handle, string $chunk) use (&$content, &$received, &$tooLarge, $limit): int {
            $received += strlen($chunk);
            if ($received > $limit) {
                $tooLarge = true;

                return 0; // makes curl abort the transfer
            }
            $content .= $chunk;

            return strlen($chunk);
        };

        $handle = curl_init();
        if ($handle === false) {
            throw new NetworkException('curl could not be initialised.');
        }
        curl_setopt_array($handle, $options);
        $ok = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        // The handle is released when it goes out of scope (an explicit close is deprecated since PHP 8.5).
        unset($handle);

        if ($tooLarge) {
            throw new NetworkException('Response exceeds the size limit of ' . $limit . ' bytes.');
        }
        if ($ok === false || $errno !== 0) {
            throw new NetworkException('Request failed (curl ' . $errno . '): ' . $error);
        }

        return new HttpResponse($status, $responseHeaders, $content);
    }
}
