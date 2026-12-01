<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;
use JsonException;

final class Transport
{
    private HttpTransport $http;

    public function __construct(private readonly Config $config, private readonly Telemetry $telemetry)
    {
        $this->http = $config->httpTransport ?? new NativeHttpTransport();
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $extraHeaders
     * @throws JsonException
     */
    public function request(string $method, string $url, ?array $body = null, array $extraHeaders = [], bool $snapshotResponse = false): HttpResponse
    {
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if ($payload !== null && strlen($payload) > $this->config->maxPayloadBytes) {
            throw new InvalidArgumentException("request exceeds {$this->config->maxPayloadBytes} bytes");
        }
        $headers = $this->headers($extraHeaders);
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($snapshotResponse && $this->http instanceof NativeHttpTransport) {
            return $this->http->request($method, $this->url($url), $headers, $payload,
                $this->config->timeoutMs, $this->config->maxPayloadBytes, snapshotResponse: true);
        }
        return $this->http->request($method, $this->url($url), $headers, $payload, $this->config->timeoutMs, $this->config->maxPayloadBytes);
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return resource
     */
    public function openStream(string $url, array $extraHeaders = []): mixed
    {
        return $this->http->openStream($this->url($url), $this->headers($extraHeaders), $this->config->timeoutMs);
    }

    private function url(string $url): string
    {
        if ($this->config->clientToken === '') {
            return $url;
        }
        $project = $this->config->project === '' ? '' : 'project=' . rawurlencode($this->config->project) . '&';
        return $url . '?' . $project . 'environment=' . rawurlencode($this->config->environment) . '&to_headless=true';
    }

    /** @return array<string, mixed> */
    public static function parseObject(HttpResponse $response): array
    {
        try {
            $document = json_decode($response->body, false, 129, JSON_THROW_ON_ERROR);
            $value = json_decode($response->body, true, 129, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('response is not valid JSON', previous: $error);
        }
        if (!is_object($document) || !is_array($value)) {
            throw new InvalidArgumentException('response must be a JSON object');
        }
        JsonDuplicateKeys::reject($response->body);

        return $value;
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function headers(array $extra): array
    {
        $headers = $extra + ['Accept' => 'application/json', 'User-Agent' => 'gfeature-php/' . Version::VERSION];
        $token = $this->config->tokenSource !== null ? ($this->config->tokenSource)() : ($this->config->clientToken !== '' ? $this->config->clientToken : $this->config->apiKey);
        if ($token !== '') {
            if (str_contains($token, "\r") || str_contains($token, "\n")) {
                throw new InvalidArgumentException('authorization token contains a newline');
            }
            $headers['X-Token'] = $token;
        }
        $this->telemetry->inject($headers);

        return $headers;
    }
}
