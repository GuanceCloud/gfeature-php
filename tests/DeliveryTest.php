<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\Integrity;
use GFeature\ProviderState;
use GFeature\ProviderEvent;
use GFeature\Snapshot;
use GFeature\SnapshotSource;
use GFeature\TelemetryConfig;
use OpenFeature\implementation\flags\EvaluationContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DeliveryTest extends TestCase
{
    public function testSseEventLimitCountsEmptyDataLines(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $transport = new FakeHttpTransport();
        $transport->responses = [self::response($base)];
        $transport->streams = [str_repeat("data:\n", 1_025)];
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'conformance',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            initialSnapshot: $base,
            httpTransport: $transport,
            disableSse: true,
            maxSseEventBytes: 1_024,
            telemetry: MetricsFixture::telemetry(),
        ));
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('SSE event exceeds configured limit');
            $provider->consumeSseOnce();
        } finally {
            $streamRequests = array_values(array_filter($transport->requests, static fn (array $r): bool => $r[0] === 'STREAM'));
            self::assertSame('text/event-stream', $streamRequests[0][2]['Accept'] ?? null);
            $provider->shutdown();
        }
    }

    public function testSecurityHardeningJsonDuplicateKeysAndConfig(): void
    {
        try {
            \GFeature\JsonDuplicateKeys::reject('[');
            self::fail('expected InvalidArgumentException for unterminated array');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $config = MetricsFixture::config(
            project: 'demo',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            apiKey: 'super-secret-key',
            telemetry: MetricsFixture::telemetry(),
        );
        self::assertSame('[REDACTED]', $config->__debugInfo()['apiKey']);

        try {
            MetricsFixture::config(project: '..', environment: 'test', endpoint: 'https://flags.example.test');
            self::fail('expected InvalidArgumentException for dot segment');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $sealed = \GFeature\Integrity::seal($base);
        $sealed['integrity']['keyId'] = 'k1';
        $sealed['integrity']['signatureAlgorithm'] = 'ed25519';
        $sealed['integrity']['signature'] = base64_encode('short');
        try {
            \GFeature\Integrity::verify($sealed, ['k1' => str_repeat('a', 32)], true);
            self::fail('expected InvalidArgumentException for short signature');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testInitialRefreshFailureKeepsRetryDeadline(): void
    {
        $base = self::revision(
            ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'],
            1,
            'snapshot-1',
            1,
        );
        $transport = new FakeHttpTransport();
        $transport->responses = [
            new HttpResponse(503, [], ''),
            self::response(self::revision($base, 2, 'snapshot-2', 2)),
        ];
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'conformance',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            initialSnapshot: $base,
            httpTransport: $transport,
            disableSse: true,
            refreshIntervalMs: 3_600_000,
            retryInitialMs: 10,
            retryMaxMs: 10,
            jitterRatio: 0,
            telemetry: MetricsFixture::telemetry(),
        ));
        try {
            usleep(20_000);
            $provider->resolveIntegerValue('disabled', 99);
            self::assertSame(2, $provider->diagnostics()->revision);
            self::assertCount(2, $transport->requests);
        } finally {
            $provider->shutdown();
        }
    }

    public function testFutureCacheTimestampFailsClosed(): void
    {
        $cacheDir = sys_get_temp_dir() . '/gfeature-php-future-' . bin2hex(random_bytes(8));
        mkdir($cacheDir, 0750, true);
        $snapshot = self::revision(
            ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'],
            1,
            'snapshot-1',
            1,
        );
        $cache = $cacheDir . '/conformance-test.json';
        file_put_contents($cache, (new Snapshot(Integrity::seal($snapshot)))->toJson());
        touch($cache, time() + 60);
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'conformance',
            environment: 'test',
            cacheDir: $cacheDir,
            telemetry: MetricsFixture::telemetry(),
        ));
        try {
            $details = $provider->resolveIntegerValue('disabled', 99);
            self::assertSame(99, $details->getValue());
            self::assertNotNull($details->getError());
        } finally {
            $provider->shutdown();
            unlink($cache);
            rmdir($cacheDir);
        }
    }

    public function testGeneratedTimePreventsFreshCacheMtimeExtendingStaleUse(): void
    {
        $cacheDir = sys_get_temp_dir() . '/gfeature-php-generated-' . bin2hex(random_bytes(8));
        mkdir($cacheDir, 0750, true);
        $snapshot = self::revision(
            ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'],
            1,
            'snapshot-1',
            1,
        );
        $snapshot['generatedAt'] = '2000-01-01T00:00:00Z';
        $cache = $cacheDir . '/conformance-test.json';
        file_put_contents($cache, (new Snapshot(Integrity::seal($snapshot)))->toJson());
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'conformance', environment: 'test', cacheDir: $cacheDir,
            maxStaleMs: 1_000, telemetry: MetricsFixture::telemetry(),
        ));
        try {
            $details = $provider->resolveIntegerValue('disabled', 99);
            self::assertSame(99, $details->getValue());
            self::assertNotNull($details->getError());
        } finally {
            $provider->shutdown();
            unlink($cache);
            rmdir($cacheDir);
        }
    }

    public function testSseRefreshCacheAndRevisionImmutability(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $published = self::revision($base, 2, 'snapshot-2', 2);
        unset($published['flags']['rollout']);
        $transport = new FakeHttpTransport();
        $transport->responses = [
            self::response(self::revision($base, 1, 'snapshot-1', 1)),
            self::response($published),
            self::response(self::revision($base, 2, 'changed-etag', 3)),
        ];
        $transport->streams = ["id: 2\nevent: snapshot\ndata: {\"revision\":2,\"etag\":\"snapshot-2\"}\n\n"];
        $cacheDir = sys_get_temp_dir() . '/gfeature-php-' . bin2hex(random_bytes(8));
        $writerConfig = MetricsFixture::config(
            project: 'conformance',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            httpTransport: $transport,
            cacheDir: $cacheDir,
            refreshIntervalMs: 3_600_000,
            jitterRatio: 0,
            telemetry: MetricsFixture::telemetry(),
        );
        $provider = new GFeatureProvider($writerConfig);
        $changed = [];
        $stale = [];
        $provider->addEventListener(ProviderEvent::CONFIGURATION_CHANGED, function (array $details) use (&$changed): void { $changed[] = $details; });
        $provider->addEventListener(ProviderEvent::STALE, function (array $details) use (&$stale): void { $stale[] = $details; });
        try {
            $provider->consumeSseOnce();
            self::fail('closed fake SSE stream should raise');
        } catch (RuntimeException $error) {
            self::assertSame('SSE stream closed', $error->getMessage());
        }
        self::assertSame(2, $provider->diagnostics()->revision);
        self::assertSame([['flagsChanged' => ['disabled', 'rollout'], 'revision' => 2]], $changed);
        self::assertSame('1', $transport->requests[1][2]['Last-Event-ID']);
        try {
            $provider->refresh();
            self::fail('immutable revision change should raise');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('immutable content', $error->getMessage());
        }
        self::assertSame(ProviderState::STALE, $provider->diagnostics()->state);
        self::assertCount(1, $stale);
        self::assertStringContainsString('immutable content', $stale[0]['message']);
        $provider->shutdown();

        $cached = new GFeatureProvider(MetricsFixture::config('conformance', 'test', cacheDir: $writerConfig->cacheDir, telemetry: MetricsFixture::telemetry()));
        self::assertSame(ProviderState::STALE, $cached->diagnostics()->state);
        self::assertSame(SnapshotSource::CACHE, $cached->diagnostics()->snapshotSource);
        $removed = $cached->resolveBooleanValue('rollout', false, new EvaluationContext('user-3'));
        self::assertFalse($removed->getValue());
        self::assertNull($removed->getVariant());
        self::assertSame('FLAG_NOT_FOUND', $removed->getError()?->getResolutionErrorCode()->getValue());
        $cached->shutdown();
        foreach (glob($writerConfig->cacheDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($writerConfig->cacheDir);
        rmdir($cacheDir);
    }

    public function testReadyAfterRefreshError(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $full = self::response(self::revision($base, 5, 'snapshot-5', 5));
        $empty = new HttpResponse(404, [], '{"errorCode":"VIEW_EMPTY","metadata":{"revision":2}}');
        $laterEmpty = new HttpResponse(404, [], '{"errorCode":"VIEW_EMPTY","metadata":{"revision":6}}');
        foreach ([[$empty, 503, $empty, 2], [$empty, 503, $full, 5], [$full, 403, $full, 5], [$full, 403, $laterEmpty, 6]] as [$initial, $status, $recovery, $revision]) {
            $transport = new FakeHttpTransport();
            $transport->responses = [$initial, new HttpResponse($status, [], ''), $recovery, $recovery];
            $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test',
                endpoint: 'https://flags.example.test', httpTransport: $transport, refreshIntervalMs: 3_600_000,
                disableSse: true));
            $events = [];
            foreach ([ProviderEvent::ERROR, ProviderEvent::READY] as $event) {
                $provider->addEventListener($event, function () use (&$events, $event): void { $events[] = $event; });
            }
            try {
                self::assertRejectedRefresh($provider, (string) $status);
                self::assertSame(ProviderState::NOT_READY, $provider->diagnostics()->state);
                $provider->refresh();
                $provider->refresh();
                self::assertSame([ProviderEvent::ERROR, ProviderEvent::READY], $events);
                self::assertSame(ProviderState::READY, $provider->diagnostics()->state);
                self::assertSame($revision, $provider->diagnostics()->revision);
                self::assertSame($recovery === $full ? 5 : 99, $provider->resolveIntegerValue('disabled', 99)->getValue());
            } finally {
                $provider->shutdown();
            }
        }
    }

    public function testEmptyViewRecoveryEmitsAddedFlagsAndRejectsOlderEmptyResponses(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $fourth = self::revision($base, 4, 'snapshot-4', 4);
        $keys = array_keys($fourth['flags']);
        sort($keys, SORT_STRING);
        $empty = static fn (int $revision) => new HttpResponse(404, [], json_encode([
            'errorCode' => 'VIEW_EMPTY', 'metadata' => ['revision' => $revision],
        ], JSON_THROW_ON_ERROR));
        $transport = new FakeHttpTransport();
        $transport->responses = [
            $empty(2), $empty(2), self::response($fourth), self::response($fourth),
            $empty(1), $empty(3), $empty(4), self::response(self::revision($base, 3, 'snapshot-3', 3)), $empty(5),
        ];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test',
            endpoint: 'https://flags.example.test', httpTransport: $transport, refreshIntervalMs: 3_600_000,
            disableSse: true, telemetry: MetricsFixture::telemetry()));
        $changed = [];
        $provider->addEventListener(ProviderEvent::CONFIGURATION_CHANGED, function (array $event) use (&$changed): void {
            $changed[] = $event;
        });
        try {
            $provider->refresh();
            self::assertSame(2, $provider->diagnostics()->revision);
            $provider->refresh();
            $provider->refresh();
            self::assertSame([['flagsChanged' => $keys, 'revision' => 4]], $changed);
            foreach ([1, 3, 4] as $revision) {
                self::assertRejectedRefresh($provider, 'VIEW_EMPTY');
                self::assertSame(4, $provider->diagnostics()->revision);
                self::assertSame(4, $provider->resolveIntegerValue('disabled', 99)->getValue());
            }
            self::assertRejectedRefresh($provider, 'regressed');
            self::assertCount(1, $changed);
            $provider->refresh();
            self::assertSame(['flagsChanged' => $keys, 'revision' => 5], $changed[1]);
        } finally {
            $provider->shutdown();
        }
    }

    public function testDeniedAndEmptySnapshotsDoNotRestoreOldCache(): void
    {
        $cacheDir = sys_get_temp_dir() . '/gfeature-php-invalidation-' . bin2hex(random_bytes(8));
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $first = self::revision($base, 1, 'snapshot-1', 1);
        $third = self::revision($base, 3, 'snapshot-3', 3);
        $transport = new FakeHttpTransport();
        $transport->responses = [
            self::response($first),
            new HttpResponse(503, [], ''),
            new HttpResponse(403, [], '{"errorCode":"FORBIDDEN"}'),
            new HttpResponse(503, [], ''),
            self::response($first),
            new HttpResponse(404, [], '{"errorCode":"VIEW_EMPTY","metadata":{"revision":2}}'),
            self::response($first),
            self::response($third),
        ];
        $config = MetricsFixture::config('conformance', 'test', endpoint: 'https://flags.example.test',
            httpTransport: $transport, refreshIntervalMs: 3_600_000, retryInitialMs: 60_000, retryMaxMs: 60_000,
            cacheDir: $cacheDir, disableSse: true, telemetry: MetricsFixture::telemetry());
        $provider = new GFeatureProvider($config);
        try {
            self::assertRejectedRefresh($provider, '503');
            self::assertSame(1, $provider->resolveIntegerValue('disabled', 99)->getValue());
            self::assertRejectedRefresh($provider, '403');
            self::assertSame(99, $provider->resolveIntegerValue('disabled', 99)->getValue());
            self::assertRejectedInitialization($config, '503');

            $provider->refresh();
            self::assertArrayNotHasKey('If-None-Match', $transport->requests[4][2]);
            $provider->refresh();
            self::assertSame(2, $provider->diagnostics()->revision);
            self::assertSame('FLAG_NOT_FOUND', $provider->resolveIntegerValue('disabled', 99)
                ->getError()?->getResolutionErrorCode()->getValue());
            self::assertRejectedInitialization($config, 'empty-view revision');
            $restarted = new GFeatureProvider($config);
            self::assertSame(3, $restarted->diagnostics()->revision);
            $restarted->shutdown();
        } finally {
            $provider->shutdown();
            foreach (glob($config->cacheDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($config->cacheDir);
            rmdir($cacheDir);
        }
    }

    public function testSseAuthorizationFailureImmediatelyInvalidatesCurrentSnapshot(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $transport = new FakeHttpTransport();
        $transport->responses = [self::response(self::revision($base, 1, 'snapshot-1', 1))];
        $transport->streams = [new RuntimeException('SSE endpoint returned HTTP 401', 401)];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', endpoint: 'https://flags.example.test',
            httpTransport: $transport, refreshIntervalMs: 3_600_000,
            disableSse: true, telemetry: MetricsFixture::telemetry()));
        try {
            try {
                $provider->consumeSseOnce();
                self::fail('Expected SSE handshake to fail');
            } catch (RuntimeException $error) {
                self::assertSame(401, $error->getCode());
            }
            self::assertSame(99, $provider->resolveIntegerValue('disabled', 99)->getValue());
        } finally {
            $provider->shutdown();
        }
    }

    public function testReentrantAuthorizationFailureBlocksOlderResponseWithoutCache(): void
    {
        $base = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $transport = new FakeHttpTransport();
        $transport->responses = [self::response(self::revision($base, 1, 'snapshot-1', 1))];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', endpoint: 'https://flags.example.test',
            httpTransport: $transport, refreshIntervalMs: 3_600_000, retryInitialMs: 60_000, retryMaxMs: 60_000,
            disableSse: true, telemetry: MetricsFixture::telemetry()));
        $transport->responses = [
            static function () use ($provider, $base): HttpResponse {
                self::assertRejectedRefresh($provider, '403');
                return self::response(self::revision($base, 2, 'snapshot-2', 2));
            },
            new HttpResponse(403, [], '{"errorCode":"FORBIDDEN"}'),
        ];
        try {
            self::assertRejectedRefresh($provider, 'superseded by invalidation');
            self::assertSame(99, $provider->resolveIntegerValue('disabled', 99)->getValue());
        } finally {
            $provider->shutdown();
        }
    }

    private static function assertRejectedRefresh(GFeatureProvider $provider, string $message): void
    {
        try {
            $provider->refresh();
            self::fail('Expected refresh to fail');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    private static function assertRejectedInitialization(Config $config, string $message): void
    {
        try {
            new GFeatureProvider($config);
            self::fail('Expected initialization to fail');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    /** @param array<string, mixed> $snapshot */
    private static function response(array $snapshot): HttpResponse
    {
        return new HttpResponse(200, ['content-type' => 'application/json'], (new Snapshot(Integrity::seal($snapshot)))->toJson());
    }

    /** @param array<string, mixed> $source @return array<string, mixed> */
    private static function revision(array $source, int $revision, string $etag, int $value): array
    {
        $source['revision'] = $revision;
        $source['etag'] = $etag;
        $source['flags']['disabled']['offVariant'] = 'one';
        $source['flags']['disabled']['variants']['one'] = $value;

        return $source;
    }
}
