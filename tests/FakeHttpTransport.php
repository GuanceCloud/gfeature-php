<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\HttpResponse;
use GFeature\HttpTransport;
use RuntimeException;

final class FakeHttpTransport implements HttpTransport
{
    /** @var list<HttpResponse|callable(string, string, array<string, string>, ?string): HttpResponse> */
    public array $responses = [];
    /** @var list<string|RuntimeException> */
    public array $streams = [];
    /** @var list<array{string, string, array<string, string>, ?string}> */
    public array $requests = [];

    public function request(string $method, string $url, array $headers, ?string $body, float $timeoutMs, int $maxBytes): HttpResponse
    {
        $this->requests[] = [$method, $url, $headers, $body];
        $next = array_shift($this->responses);
        if ($next === null) {
            throw new RuntimeException('no fake response queued');
        }

        return is_callable($next) ? $next($method, $url, $headers, $body) : $next;
    }

    /** @return resource */
    public function openStream(string $url, array $headers, float $timeoutMs): mixed
    {
        $this->requests[] = ['STREAM', $url, $headers, null];
        $payload = array_shift($this->streams);
        if ($payload === null) {
            throw new RuntimeException('no fake stream queued');
        }
        if ($payload instanceof RuntimeException) throw $payload;
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('failed to create fake stream');
        }
        fwrite($stream, $payload);
        rewind($stream);

        return $stream;
    }
}
