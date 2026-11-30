<?php

declare(strict_types=1);

namespace GFeature;

use RuntimeException;

final class SseConsumer
{
    /** @param callable(): bool|null $shouldStop */
    public static function consume(SnapshotRuntime $runtime, mixed $shouldStop = null): void
    {
        $generation = $runtime->authorizationGeneration();
        $current = $runtime->currentSnapshot();
        $headers = ['Accept' => 'text/event-stream'];
        if ($current !== null) {
            $headers['Last-Event-ID'] = (string) $current->revision();
        }
        try {
            $stream = $runtime->transport->openStream($runtime->eventsUrl(), $headers);
        } catch (RuntimeException $error) {
            if (in_array($error->getCode(), [401, 403], true)) {
                $runtime->invalidateSseAuthorization($error, $generation);
            }
            throw $error;
        }
        $runtime->setSseConnected(true);
        $eventType = '';
        $data = '';
        $hasData = false;
        $bytes = 0;
        try {
            while (($shouldStop === null || !$shouldStop()) && !feof($stream)) {
                $line = fgets($stream, max(1, $runtime->config->maxSseEventBytes + 2));
                if ($line === false) {
                    break;
                }
                if (strlen($line) > $runtime->config->maxSseEventBytes || (!str_ends_with($line, "\n") && !feof($stream))) {
                    throw new RuntimeException('SSE line exceeds configured limit');
                }
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    self::dispatch($runtime, $eventType, $data);
                    $eventType = '';
                    $data = '';
                    $hasData = false;
                    $bytes = 0;
                    continue;
                }
                if (str_starts_with($line, ':')) {
                    continue;
                }
                [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
                $value = str_starts_with($value, ' ') ? substr($value, 1) : $value;
                if ($field === 'event') {
                    $eventType = $value;
                } elseif ($field === 'data') {
                    $bytes += strlen($value) + 1;
                    if ($bytes > $runtime->config->maxSseEventBytes) {
                        throw new RuntimeException('SSE event exceeds configured limit');
                    }
                    if ($hasData) {
                        $data .= "\n";
                    }
                    $data .= $value;
                    $hasData = true;
                }
            }
            if ($shouldStop === null || !$shouldStop()) {
                throw new RuntimeException('SSE stream closed');
            }
        } finally {
            $runtime->setSseConnected(false);
            fclose($stream);
        }
    }

    private static function dispatch(SnapshotRuntime $runtime, string $eventType, string $data): void
    {
        if ($data === '') {
            return;
        }
        $runtime->recordSseEvent($eventType);
        if ($eventType !== 'snapshot') {
            return;
        }
        try {
            $event = json_decode($data, true, 129, JSON_THROW_ON_ERROR);
            JsonDuplicateKeys::reject($data);
            if (!is_array($event)) {
                throw new RuntimeException('malformed event');
            }
            $revision = $event['revision'] ?? null;
            $etag = $event['etag'] ?? '';
            if (!is_int($revision) || $revision < 1 || !is_string($etag)) {
                throw new RuntimeException('malformed event');
            }
        } catch (\Throwable) {
            $runtime->warning('gfeature ignored malformed SSE event');
            return;
        }
        $current = $runtime->currentSnapshot();
        if ($current !== null && ($revision < $current->revision() || ($revision === $current->revision() && ($etag === '' || $etag === $current->etag())))) {
            return;
        }
        $runtime->refresh();
    }
}
