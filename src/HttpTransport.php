<?php

declare(strict_types=1);

namespace GFeature;

interface HttpTransport
{
    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers, ?string $body, float $timeoutMs, int $maxBytes): HttpResponse;

    /**
     * @param array<string, string> $headers
     * @return resource
     */
    public function openStream(string $url, array $headers, float $timeoutMs): mixed;
}
