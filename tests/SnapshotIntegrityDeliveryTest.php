<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\SnapshotSource;
use GFeature\TelemetryConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SnapshotIntegrityDeliveryTest extends TestCase
{
    public function testBackendChecksumIsRequiredForDeliveryAndCache(): void
    {
        $payload = file_get_contents(dirname(__DIR__) . '/testdata/snapshot-integrity/backend-checksum.json');
        self::assertIsString($payload);
        $directory = sys_get_temp_dir() . '/gfeature-php-checksum-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $transport = new FakeHttpTransport();
        $endpoint = 'https://flags.example.test';
        $liveCache = $directory . '/live';
        $config = self::config($liveCache, $endpoint, $transport);
        $weakTag = 'W/"snapshot-5-server_snapshot"';
        $transport->responses = [new HttpResponse(200, ['ETag' => $weakTag], $payload)];
        try {
            $live = new GFeatureProvider($config);
            try {
                self::assertSame('紧凑', $live->resolveStringValue('layout', 'fallback')->getValue());

                $transport->responses = [new HttpResponse(304, ['ETag' => $weakTag], '')];
                $live->refresh();
                self::assertSame('"snapshot-5-server_snapshot"', $transport->requests[1][2]['If-None-Match']);

                $bare = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                $integrity = $bare['integrity'];
                unset($bare['integrity']);
                $invalid = [
                    $bare,
                    [...$bare, 'integrity' => null],
                    [...$bare, 'integrity' => [...$integrity, 'algorithm' => 'sha512']],
                    [...$bare, 'integrity' => [...$integrity, 'canonicalization' => 'jcs']],
                    [...$bare, 'integrity' => [...$integrity, 'checksum' => str_repeat('A', 64)]],
                    [...$bare, 'integrity' => [...$integrity, 'signature' => '']],
                    [...$bare, 'revision' => 6, 'integrity' => $integrity],
                ];
                foreach ($invalid as $index => $candidate) {
                    $rejected = json_encode($candidate, JSON_THROW_ON_ERROR);
                    $transport->responses = [new HttpResponse(200, [], $rejected)];
                    try {
                        $live->refresh();
                        self::fail('invalid snapshot was installed on refresh');
                    } catch (\InvalidArgumentException) {
                        self::assertSame(5, $live->diagnostics()->revision);
                    }

                    $invalidCache = $directory . '/invalid-' . $index;
                    mkdir($invalidCache);
                    $transport->responses = [new HttpResponse(200, [], $rejected)];
                    self::assertInitializationRejected(
                        self::config($invalidCache, $endpoint, $transport), 'initial snapshot refresh failed'
                    );

                    file_put_contents($invalidCache . '/ws1-prod.json', $rejected);
                    self::assertInitializationRejected(
                        self::config($invalidCache, '', $transport), 'no valid snapshot'
                    );
                }
            } finally {
                $live->shutdown();
            }

            $transport->responses = [new HttpResponse(503, [], '')];
            $cached = new GFeatureProvider($config);
            try {
                self::assertSame(SnapshotSource::CACHE, $cached->diagnostics()->snapshotSource);
                self::assertSame(5, $cached->diagnostics()->revision);
                self::assertSame('紧凑', $cached->resolveStringValue('layout', 'fallback')->getValue());
            } finally {
                $cached->shutdown();
            }

            $transport->responses = [new HttpResponse(200, [], $payload)];
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('signing is disabled');
            self::config($liveCache, $endpoint, $transport, true);
        } finally {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }

    private static function config(
        string $cache, string $endpoint, FakeHttpTransport $transport, bool $requireSignature = false,
    ): Config {
        return MetricsFixture::config(
            'ws1', 'prod', endpoint: $endpoint, cacheDir: $cache, httpTransport: $transport,
            maxStaleMs: 3650 * 24 * 60 * 60 * 1000, disableSse: true, refreshIntervalMs: 3_600_000,
            retryInitialMs: 3_600_000, retryMaxMs: 3_600_000,
            requireSignedSnapshots: $requireSignature, telemetry: MetricsFixture::telemetry(),
        );
    }

    private static function assertInitializationRejected(Config $config, string $message): void
    {
        try {
            $provider = new GFeatureProvider($config);
            $provider->shutdown();
            self::fail('invalid snapshot was installed on startup');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }
}
