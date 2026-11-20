<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDirectCacheScopeIncludesCenterAndCredential(): void
    {
        $scope = static fn (string $endpoint, string $key): string =>
            (new Config('demo', 'test', endpoint: $endpoint, apiKey: $key, cacheDir: '/cache'))->cacheDir;
        $first = $scope('https://one.test', 'first');
        self::assertSame($first, $scope('https://one.test/', 'first'));
        self::assertNotSame($first, $scope('https://two.test', 'first'));
        self::assertNotSame($first, $scope('https://one.test', 'other'));
        self::assertNotSame('/cache', $first);
    }

    public function testEnvironmentDurationsUseCommonUnits(): void
    {
        $config = Config::fromEnvironment([
            'GFEATURE_ENDPOINT' => 'https://flags.example.test',
            'GFEATURE_PROJECT' => 'demo',
            'GFEATURE_ENVIRONMENT' => 'test',
            'GFEATURE_REFRESH_INTERVAL' => '1.5m',
            'GFEATURE_TIMEOUT' => '500ms',
            'GFEATURE_MAX_STALE' => '6h',
            'GFEATURE_RETRY_INITIAL' => '250ms',
            'GFEATURE_RETRY_MAX' => '30s',
        ]);
        self::assertSame(90_000.0, $config->refreshIntervalMs);
        self::assertSame(500.0, $config->timeoutMs);
        self::assertSame(21_600_000.0, $config->maxStaleMs);
        self::assertSame(250.0, $config->retryInitialMs);
        self::assertSame(30_000.0, $config->retryMaxMs);
    }

    public function testInvalidDurationIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Config::fromEnvironment([
            'GFEATURE_ENDPOINT' => 'https://flags.example.test',
            'GFEATURE_PROJECT' => 'demo',
            'GFEATURE_ENVIRONMENT' => 'test',
            'GFEATURE_TIMEOUT' => 'tomorrow',
        ]);
    }

    public function testEmbeddedEndpointCredentialsAreRejected(): void
    {
        foreach ([
            'https://user:secret@flags.example.test',
            'https://flags.example.test?token=secret',
            'https://flags.example.test#fragment',
        ] as $endpoint) {
            try {
                new Config('demo', 'test', endpoint: $endpoint);
                self::fail("unsafe endpoint was accepted: {$endpoint}");
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('without credentials', $error->getMessage());
            }
        }
    }

    public function testNonFiniteDeliveryConfigurationIsRejected(): void
    {
        foreach ([
            ['timeoutMs' => NAN],
            ['retryMaxMs' => INF],
            ['jitterRatio' => NAN],
        ] as $override) {
            try {
                new Config(
                    project: 'demo',
                    environment: 'test',
                    endpoint: 'https://flags.example.test',
                    timeoutMs: $override['timeoutMs'] ?? 2_000,
                    retryMaxMs: $override['retryMaxMs'] ?? 30_000,
                    jitterRatio: $override['jitterRatio'] ?? 0.2,
                );
                self::fail('non-finite configuration was accepted');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
