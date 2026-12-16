<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Net\HttpClient;
use App\Net\HttpResponse;
use LogicException;
use Throwable;

/**
 * Scripted HttpClient: answers come from a queue (or a handler); every request is recorded.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:?string,timeout:int}> */
    public array $requests = [];

    /** @var list<HttpResponse|Throwable|callable(string,string):HttpResponse> */
    private array $queue = [];

    /** @var (callable(string,string):HttpResponse)|null */
    private $fallback = null;

    public function push(HttpResponse|Throwable|callable $answer): self
    {
        $this->queue[] = $answer;

        return $this;
    }

    /** @param array<string,string> $headers */
    public function pushStatus(int $status, string $body = '', array $headers = []): self
    {
        return $this->push(new HttpResponse($status, array_change_key_case($headers, CASE_LOWER), $body));
    }

    /** @param callable(string,string):HttpResponse $handler answers every request once the queue is empty */
    public function fallback(callable $handler): self
    {
        $this->fallback = $handler;

        return $this;
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutS = 30): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutS];

        $answer = array_shift($this->queue) ?? $this->fallback;
        if ($answer === null) {
            throw new LogicException('FakeHttpClient: unexpected request ' . $method . ' ' . $url);
        }
        if ($answer instanceof Throwable) {
            throw $answer;
        }
        if ($answer instanceof HttpResponse) {
            return $answer;
        }

        return $answer($method, $url);
    }

    public function count(): int
    {
        return count($this->requests);
    }
}
