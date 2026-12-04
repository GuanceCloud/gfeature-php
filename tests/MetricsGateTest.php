<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\Mode;
use GFeature\TelemetryConfig;
use OpenFeature\implementation\flags\EvaluationContext;
use PHPUnit\Framework\TestCase;

final class MetricsGateTest extends TestCase
{
    public function testMissingExportAndRecoveryInBothModes(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        foreach (Mode::cases() as $mode) {
            $http = new FakeHttpTransport();
            $options = ['mode' => $mode, 'environment' => 'test', 'project' => 'conformance',
                'httpTransport' => $http, 'disableRemoteHealthCheck' => true];
            $options += $mode === Mode::LOCAL_SNAPSHOT ? ['initialSnapshot' => $snapshot] : ['endpoint' => 'https://flags.invalid'];
            foreach ([new TelemetryConfig(), new TelemetryConfig(disabled: true)] as $disabled) {
                try {
                    new GFeatureProvider(new Config(...($options + ['telemetry' => $disabled])));
                    self::fail('missing metrics exporter admitted');
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('OpenTelemetry Metrics', $e->getMessage());
                }
            }
            $sink = MetricsFixture::telemetry();
            $healthy = true;
            $telemetry = new TelemetryConfig(meterProvider: $sink->meterProvider,
                exportedPipelines: static function () use (&$healthy, $sink) { return $healthy ? ($sink->exportedPipelines)() : []; });
            $provider = new GFeatureProvider(new Config(...($options + ['telemetry' => $telemetry])));
            $reply = new HttpResponse(200, [], '{"key":"rollout","value":true,"reason":"STATIC","variant":"on"}');
            $http->responses = [$reply, $reply, $reply];
            $ctx = new EvaluationContext('user-3');
            try {
                self::assertTrue($provider->resolveWithMetadata('rollout', false, $ctx)->value);
                $healthy = false;
                self::assertTrue($provider->resolveWithMetadata('rollout', false, $ctx)->value);
                $healthy = true;
                self::assertTrue($provider->resolveWithMetadata('rollout', false, $ctx)->value);
                self::assertCount($mode === Mode::REMOTE_OFREP ? 3 : 0, $http->requests);
            } finally { $provider->shutdown(); }
        }
    }
}
