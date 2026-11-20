<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\ProviderState;
use GFeature\ProviderEvent;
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
        $provider = new GFeatureProvider(new Config(
            project: 'conformance',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            initialSnapshot: $base,
            httpTransport: $transport,
            disableSse: true,
            maxSseEventBytes: 1_024,
            telemetry: new TelemetryConfig(disabled: true),
        ));
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('SSE event exceeds configured limit');
            $provider->consumeSseOnce();
        } finally {
            $provider->shutdown();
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
        $provider = new GFeatureProvider(new Config(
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
            telemetry: new TelemetryConfig(disabled: true),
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
        file_put_contents($cache, json_encode($snapshot, JSON_THROW_ON_ERROR));
        touch($cache, time() + 60);
        $provider = new GFeatureProvider(new Config(
            project: 'conformance',
            environment: 'test',
            cacheDir: $cacheDir,
            telemetry: new TelemetryConfig(disabled: true),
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
        file_put_contents($cache, json_encode($snapshot, JSON_THROW_ON_ERROR));
        $provider = new GFeatureProvider(new Config(
            project: 'conformance', environment: 'test', cacheDir: $cacheDir,
            maxStaleMs: 1_000, telemetry: new TelemetryConfig(disabled: true),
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
        $writerConfig = new Config(
            project: 'conformance',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            httpTransport: $transport,
            cacheDir: $cacheDir,
            refreshIntervalMs: 3_600_000,
            jitterRatio: 0,
            telemetry: new TelemetryConfig(disabled: true),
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

        $cached = new GFeatureProvider(new Config('conformance', 'test', cacheDir: $writerConfig->cacheDir, telemetry: new TelemetryConfig(disabled: true)));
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

    /** @param array<string, mixed> $snapshot */
    private static function response(array $snapshot): HttpResponse
    {
        return new HttpResponse(200, ['content-type' => 'application/json'], json_encode($snapshot, JSON_THROW_ON_ERROR));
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
