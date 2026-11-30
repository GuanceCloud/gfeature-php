<?php

declare(strict_types=1);

namespace GFeature;

use RuntimeException;

final class NativeHttpTransport implements HttpTransport
{
    public function request(string $method, string $url, array $headers, ?string $body, float $timeoutMs, int $maxBytes, bool $snapshotResponse = false): HttpResponse
    {
        $deadlineNs = hrtime(true) + (int) ($timeoutMs * 1_000_000);
        $stream = $this->open($method, $url, $headers, $body, $timeoutMs);
        try {
            $metadata = stream_get_meta_data($stream);
            $responseHeaders = $this->responseHeaders($metadata['wrapper_data'] ?? []);
            $status = $this->status($responseHeaders);
            $payload = '';
            if (!$snapshotResponse || $status === 200 || $status === 404) {
                try {
                    $payload = $this->readBounded($stream, $snapshotResponse && $status === 404 ? 4096 : $maxBytes, $deadlineNs);
                } catch (RuntimeException $error) {
                    if (!$snapshotResponse || $status !== 404) throw $error;
                }
            }
        } finally {
            fclose($stream);
        }

        return new HttpResponse($status, $this->headers($responseHeaders), $payload);
    }

    /** @return resource */
    public function openStream(string $url, array $headers, float $timeoutMs): mixed
    {
        $stream = $this->open('GET', $url, $headers, null, $timeoutMs);
        try {
            $metadata = stream_get_meta_data($stream);
            $status = $this->status($this->responseHeaders($metadata['wrapper_data'] ?? []));
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("SSE endpoint returned HTTP {$status}", $status);
            }
            $this->setReadTimeout($stream, max($timeoutMs, 60_000));

            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    /**
     * @param array<string, string> $headers
     * @return resource
     */
    private function open(string $method, string $url, array $headers, ?string $body, float $timeoutMs): mixed
    {
        $lines = [];
        foreach ($headers as $key => $value) {
            if (str_contains($key, "\r") || str_contains($key, "\n") || str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new RuntimeException('HTTP header contains a newline');
            }
            $lines[] = "{$key}: {$value}";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'timeout' => $timeoutMs / 1_000,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ]]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            $error = error_get_last();
            throw new RuntimeException($error['message'] ?? 'HTTP request failed');
        }

        return $stream;
    }

    /** @param resource $stream */
    private function readBounded($stream, int $maxBytes, ?int $deadlineNs = null): string
    {
        $payload = '';
        while (!feof($stream)) {
            if ($deadlineNs !== null) {
                $remainingMs = ($deadlineNs - hrtime(true)) / 1_000_000;
                if ($remainingMs <= 0) {
                    throw new RuntimeException('HTTP response read timed out');
                }
                $this->setReadTimeout($stream, $remainingMs);
            }
            $chunk = fread($stream, max(1, min(8192, $maxBytes + 1 - strlen($payload))));
            if ($chunk === false) {
                throw new RuntimeException('HTTP response read failed');
            }
            if ($chunk === '') {
                if (feof($stream)) {
                    break;
                }
                $metadata = stream_get_meta_data($stream);
                if ($metadata['timed_out']) {
                    throw new RuntimeException('HTTP response read timed out');
                }
                throw new RuntimeException('HTTP response made no progress');
            }
            $payload .= $chunk;
            if (strlen($payload) > $maxBytes) {
                throw new RuntimeException("response exceeds {$maxBytes} bytes");
            }
        }

        return $payload;
    }

    /** @param resource $stream */
    private function setReadTimeout($stream, float $timeoutMs): void
    {
        $seconds = (int) floor($timeoutMs / 1_000);
        $microseconds = (int) ceil(fmod($timeoutMs, 1_000) * 1_000);
        if ($microseconds === 1_000_000) {
            ++$seconds;
            $microseconds = 0;
        }
        if (!stream_set_timeout($stream, $seconds, $microseconds)) {
            throw new RuntimeException('failed to configure SSE read timeout');
        }
    }

    /** @param list<string> $headers */
    private function status(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        return $status ?? 0;
    }

    /**
     * @param list<string> $headers
     * @return array<string, string>
     */
    private function headers(array $headers): array
    {
        $result = [];
        foreach ($headers as $header) {
            if (!str_contains($header, ':')) {
                continue;
            }
            [$key, $value] = explode(':', $header, 2);
            $result[strtolower(trim($key))] = trim($value);
        }

        return $result;
    }

    /** @return list<string> */
    private function responseHeaders(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }
}
