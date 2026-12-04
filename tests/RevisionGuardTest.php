<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\CacheStore;
use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\Integrity;
use GFeature\Mode;
use GFeature\Snapshot;
use GFeature\SnapshotCheckpoint;
use GFeature\SnapshotRevisionGuard;
use GFeature\TelemetryConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MemoryRevisionGuard implements SnapshotRevisionGuard
{
    public ?RuntimeException $failure = null;

    public function __construct(public ?SnapshotCheckpoint $checkpoint = null)
    {
    }

    public function checkAndAdvance(SnapshotCheckpoint $checkpoint): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->checkpoint !== null && $this->checkpoint->revision > $checkpoint->revision) {
            throw new RuntimeException('snapshot revision regressed');
        }
        if (
            $this->checkpoint !== null
            && $this->checkpoint->revision === $checkpoint->revision
            && $this->checkpoint->fingerprint !== $checkpoint->fingerprint
        ) {
            throw new RuntimeException('snapshot revision changed immutable content');
        }
        if ($this->checkpoint === null || $checkpoint->revision > $this->checkpoint->revision) {
            $this->checkpoint = $checkpoint;
        }
    }
}

final class RevisionGuardTest extends TestCase
{
    public function testCheckpointUsesSharedJcsFingerprint(): void
    {
        $vector = ConformanceTest::json('/testdata/integrity-v1/vector.json');
        $checkpoint = SnapshotCheckpoint::fromSnapshot(new Snapshot($vector['snapshot']));
        self::assertSame($vector['expectedChecksum'], $checkpoint->fingerprint);
    }

    public function testGuardBlocksReplayAndStoreFailure(): void
    {
        $current = self::snapshot(8, 8);
        $guard = new MemoryRevisionGuard(SnapshotCheckpoint::fromSnapshot($current));
        try {
            self::provider(self::snapshot(7, 7), $guard);
            self::fail('replayed snapshot was installed');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('revision guard', $error->getMessage());
        }

        try {
            self::provider(self::snapshot(8, 80), $guard);
            self::fail('same-revision content conflict was installed');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('immutable content', $error->getMessage());
        }

        $guard->failure = new RuntimeException('checkpoint store unavailable');
        try {
            self::provider($current, $guard);
            self::fail('guard store failure was ignored');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('checkpoint store unavailable', $error->getMessage());
        }
    }

    public function testGuardAdvancesBeforeCacheInstall(): void
    {
        $directory = sys_get_temp_dir() . '/gfeature-php-guard-' . bin2hex(random_bytes(8));
        mkdir($directory, 0750, true);
        $cacheConfig = MetricsFixture::config('conformance', 'test', cacheDir: $directory);
        CacheStore::save($cacheConfig, new Snapshot(Integrity::seal(self::snapshot(4, 4)->data())), []);
        $guard = new MemoryRevisionGuard();
        $provider = new GFeatureProvider(MetricsFixture::config(
            'conformance', 'test', cacheDir: $directory,
            telemetry: MetricsFixture::telemetry(), snapshotRevisionGuard: $guard,
        ));

        self::assertSame(4, $guard->checkpoint?->revision);
        $provider->shutdown();
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }

    public function testGuardIsRejectedInRemoteMode(): void
    {
        $this->expectExceptionMessage('only supported in local snapshot mode');
        MetricsFixture::config(
            'remote', 'test', endpoint: 'https://flags.example.test', mode: Mode::REMOTE_OFREP,
            snapshotRevisionGuard: new MemoryRevisionGuard(),
        );
    }

    private static function provider(Snapshot $snapshot, SnapshotRevisionGuard $guard): GFeatureProvider
    {
        return new GFeatureProvider(MetricsFixture::config(
            'conformance', 'test', initialSnapshot: $snapshot,
            telemetry: MetricsFixture::telemetry(), snapshotRevisionGuard: $guard,
        ));
    }

    private static function snapshot(int $revision, int $value): Snapshot
    {
        $data = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $data['revision'] = $revision;
        $data['etag'] = "snapshot-{$revision}";
        $data['flags']['disabled']['offVariant'] = 'one';
        $data['flags']['disabled']['variants']['one'] = $value;

        return new Snapshot($data);
    }
}
