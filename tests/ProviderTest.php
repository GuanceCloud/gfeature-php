<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\Mode;
use GFeature\ProviderState;
use GFeature\TelemetryConfig;
use GFeature\TrackingEvent;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use PHPUnit\Framework\TestCase;

final class ProviderTest extends TestCase
{
    public function testNativeDatesMatchUtcTargetingStrings(): void
    {
        $literal = '2026-01-01T08:00:00.120+08:00';
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $seen = [];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot,
            trackingHandler: static function (TrackingEvent $event) use (&$seen): void { $seen = $event->context; }));
        try {
            $provider->track('paid', new EvaluationContext('member', new Attributes([
                'whole' => new \DateTimeImmutable('2026-01-01T00:00:00Z'),
                'fraction' => new \DateTime($literal), 'literal' => $literal,
            ])));
            self::assertSame('2026-01-01T00:00:00Z', $seen['whole']);
            self::assertSame('2026-01-01T00:00:00.12Z', $seen['fraction']);
            self::assertSame($literal, $seen['literal']);
        } finally {
            $provider->shutdown();
        }
    }

    public function testNumericVariantNamesSurviveSnapshotLoading(): void
    {
        $json = '{"schemaVersion":1,"evaluatorVersion":1,"project":"shop","environment":"test","revision":1,
            "flags":{"checkout":{"key":"checkout","type":"string","enabled":true,"offVariant":"0",
            "variants":{"0":"control","1":"treatment"},
            "rules":[{"id":"experiment","percentage":[{"variant":"1","weight":10000}]}]}}}';
        foreach ([$json, json_decode($json, true, flags: JSON_THROW_ON_ERROR)] as $source) {
            $provider = new GFeatureProvider(MetricsFixture::config('shop', 'test', initialSnapshot: $source));
            try {
                $control = $provider->resolveStringValue('checkout', 'fallback');
                self::assertSame('control', $control->getValue());
                self::assertSame('0', $control->getVariant());
                $treatment = $provider->resolveStringValue('checkout', 'fallback', new EvaluationContext('buyer'));
                self::assertSame('treatment', $treatment->getValue());
                self::assertSame('1', $treatment->getVariant());
                self::assertSame('SPLIT', $treatment->getReason());
            } finally {
                $provider->shutdown();
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new GFeatureProvider(MetricsFixture::config('shop', 'test', initialSnapshot: str_replace(
            '{"0":"control","1":"treatment"}', '["control","treatment"]', $json
        )));
    }

    public function testChecksumRawInitialSnapshotPreservesJsonObjectTypes(): void
    {
        $payload = file_get_contents(dirname(__DIR__) . '/testdata/integrity-v1/checksum-roundtrip.json');
        self::assertIsString($payload);
        $vector = json_decode($payload, false, flags: JSON_THROW_ON_ERROR);
        $snapshot = json_encode($vector->snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'integrity', environment: 'test', initialSnapshot: $snapshot,
            telemetry: MetricsFixture::telemetry(),
        ));
        try {
            self::assertSame(1, $provider->diagnostics()->revision);
            self::assertFalse($provider->resolveBooleanValue('enabled', false)->getValue());
        } finally {
            $provider->shutdown();
        }
    }

    public function testNestedObjectAndListSelectDifferentGroupsThroughProvider(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $snapshot['flags']['strict-context']['rules'] = [[
            'id' => 'has-profile',
            'conditions' => [['attribute' => 'account', 'operator' => 'equals', 'value' => ['profile' => (object) []]]],
            'serve' => ['variant' => 'on'],
        ]];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot));
        try {
            $withProfile = new EvaluationContext('member', new Attributes(['account' => ['profile' => (object) []]]));
            $withList = new EvaluationContext('member', new Attributes(['account' => ['profile' => []]]));
            self::assertSame('on', $provider->resolveBooleanValue('strict-context', false, $withProfile)->getVariant());
            self::assertSame('off', $provider->resolveBooleanValue('strict-context', false, $withList)->getVariant());
        } finally {
            $provider->shutdown();
        }
    }

    public function testProviderResolvesAllTypes(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $snapshot['flags']['text'] = ['key' => 'text', 'type' => 'string', 'enabled' => true, 'offVariant' => 'value', 'variants' => ['value' => 'hello']];
        $snapshot['flags']['object'] = ['key' => 'object', 'type' => 'object', 'enabled' => true, 'offVariant' => 'value', 'variants' => ['value' => ['answer' => 42]]];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot));
        self::assertTrue($provider->resolveBooleanValue('rollout', false, new EvaluationContext('user-3'))->getValue());
        self::assertSame('hello', $provider->resolveStringValue('text', 'fallback')->getValue());
        self::assertSame(0, $provider->resolveIntegerValue('disabled', 99)->getValue());
        self::assertSame(0, $provider->resolveIntegerValue('disabled', 9_007_199_254_740_992)->getValue());
        self::assertSame(0.0, $provider->resolveFloatValue('disabled', 99.0)->getValue());
        self::assertSame(['answer' => 42], $provider->resolveObjectValue('object', [])->getValue());
        $read = $provider->resolveWithMetadata('text', 'fallback');
        self::assertSame('hello', $read->value);
        self::assertSame((int) $snapshot['revision'], $read->metadata['gfeature.snapshot_revision']);
        self::assertArrayNotHasKey('gfeature.snapshot_revision', $provider->resolveWithMetadata('text', false)->metadata);
        self::assertNotEmpty($provider->getHooks());
        self::assertSame(ProviderState::READY, $provider->diagnostics()->state);
        $provider->shutdown();
        self::assertSame(ProviderState::NOT_READY, $provider->diagnostics()->state);
        self::assertNotNull($provider->resolveBooleanValue('rollout', false)->getError());
        foreach ([
            fn () => $provider->refresh(),
            fn () => $provider->checkHealth(),
            fn () => $provider->updateTrustedSigningKeys([]),
            fn () => $provider->consumeSseOnce(),
        ] as $operation) {
            try {
                $operation();
                self::fail('operation after shutdown succeeded');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('shut down', $error->getMessage());
            }
        }
        $provider->track('closed');
        self::assertSame('track', $provider->diagnostics()->lastErrorOperation);
    }

    public function testShutdownIsTerminal(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $provider = new GFeatureProvider(MetricsFixture::config(
            'conformance', 'test', initialSnapshot: $snapshot,
            telemetry: MetricsFixture::telemetry(),
        ));
        $provider->shutdown();

        $this->expectExceptionMessage('provider is shut down');
        $provider->initialize();
    }

    public function testIntegerResolutionRejectsFractionalNumbers(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $snapshot['flags']['huge'] = [
            'key' => 'huge',
            'type' => 'number',
            'enabled' => true,
            'offVariant' => 'value',
            'variants' => ['value' => 1.5, 'safe' => 17],
        ];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot, telemetry: MetricsFixture::telemetry()));
        $details = $provider->resolveIntegerValue('huge', 17);

        self::assertSame('safe', $provider->resolveWithMetadata('huge', 17)->metadata['gfeature.fallback_variant']);
        self::assertSame(17, $details->getValue());
        self::assertNotNull($details->getError());
    }

    public function testNonInteroperableContextNumbersReturnInvalidContext(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot, telemetry: MetricsFixture::telemetry()));
        foreach ([NAN, INF, 9_007_199_254_740_992] as $value) {
            $details = $provider->resolveBooleanValue(
                'rollout', false,
                new EvaluationContext('user-3', new Attributes(['value' => $value])),
            );
            self::assertFalse($details->getValue());
            self::assertNotNull($details->getError());
        }
        $unicode = $provider->resolveBooleanValue(
            'rollout', false,
            new EvaluationContext('user-3', new Attributes(['value' => "\xED\xA0\x80"])),
        );
        self::assertNotNull($unicode->getError());
        $unicodeKey = $provider->resolveBooleanValue(
            'rollout', false,
            new EvaluationContext('user-3', new Attributes(["\xED\xA0\x80" => true])),
        );
        self::assertNotNull($unicodeKey->getError());
        $unicodeTarget = $provider->resolveBooleanValue(
            'rollout', false, new EvaluationContext("\xED\xA0\x80"),
        );
        self::assertNotNull($unicodeTarget->getError());

        $shared = [0];
        for ($level = 0; $level < 17; ++$level) {
            $shared = [$shared, $shared];
        }
        $oversized = $provider->resolveBooleanValue(
            'rollout', false,
            new EvaluationContext('user-3', new Attributes(['value' => $shared])),
        );
        self::assertNotNull($oversized->getError());
        $provider->shutdown();
    }

    public function testProviderWorksThroughOpenFeatureApi(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot, telemetry: MetricsFixture::telemetry()));
        $api = OpenFeatureAPI::getInstance();
        $api->setProvider($provider);
        $client = $api->getClient();
        self::assertTrue($client->getBooleanValue('rollout', false, new EvaluationContext('user-3')));
    }

    public function testRemoteHealthAndDynamicToken(): void
    {
        $transport = new FakeHttpTransport();
        $transport->responses = [
            new HttpResponse(204, [], ''),
            new HttpResponse(200, ['content-type' => 'application/json'], '{"key":"remote","value":true,"variant":"on","reason":"TARGETING_MATCH","metadata":{"gfeature.snapshot_revision":7}}'),
            new HttpResponse(503, [], '{"errorCode":"GENERAL"}'),
            new HttpResponse(200, [], '{"key":"remote","value":false,"variant":"off","reason":"SPLIT"}'),
            new HttpResponse(200, [], '{"key":"remote","variant":"on","reason":"SPLIT","metadata":{"gfeature.flag_version":"R5"}}'),
        ];
        $calls = 0;
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'remote',
            environment: 'test',
            endpoint: 'https://flags.example.test',
            mode: Mode::REMOTE_OFREP,
            httpTransport: $transport,
            tokenSource: function () use (&$calls): string { return 'token-' . ++$calls; },
            telemetry: MetricsFixture::telemetry(),
        ));
        $result = $provider->resolveWithMetadata('remote', false, new EvaluationContext('user-1', new Attributes(['country' => 'SG'])));
        self::assertTrue($result->value);
        self::assertSame('on', $result->variant);
        self::assertSame(7, $result->metadata['gfeature.snapshot_revision']);
        $other = new EvaluationContext('user-2');
        $failed = $provider->resolveWithMetadata('remote', false, $other);
        self::assertFalse($failed->value);
        self::assertNull($failed->variant);
        self::assertSame('GENERAL', $failed->errorCode);
        $recovered = $provider->resolveWithMetadata('remote', true, $other);
        self::assertFalse($recovered->value);
        self::assertSame('off', $recovered->variant);
        self::assertSame('', $recovered->errorCode);
        self::assertArrayNotHasKey('gfeature.snapshot_revision', $recovered->metadata);
        self::assertArrayNotHasKey('gfeature.snapshot_revision', $failed->metadata);
        $missing = $provider->resolveWithMetadata('remote', false, $other);
        self::assertSame('PARSE_ERROR', $missing->errorCode);
        self::assertFalse($missing->value);
        self::assertSame(['gfeature.flag_version' => 'R5'], $missing->metadata);
        self::assertCount(5, $transport->requests);
        self::assertSame('token-1', $transport->requests[0][2]['X-Token']);
        foreach (['user-1', 'user-2', 'user-2', 'user-2'] as $index => $subject) {
            [, , $headers, $body] = $transport->requests[$index + 1];
            self::assertSame($subject, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['context']['targetingKey']);
            self::assertSame('token-' . ($index + 2), $headers['X-Token']);
        }
    }

    public function testRemoteCodeDefaultPreservesCallerIntegerRange(): void
    {
        $transport = new FakeHttpTransport();
        $transport->responses = [
            new HttpResponse(204, [], ''),
            new HttpResponse(200, ['content-type' => 'application/json'], '{"key":"remote","reason":"DEFAULT"}'),
            new HttpResponse(200, [], '{"key":"remote","reason":"SPLIT","variant":"B"}'),
        ];
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'remote', environment: 'test', endpoint: 'https://flags.example.test',
            mode: Mode::REMOTE_OFREP, httpTransport: $transport,
            telemetry: MetricsFixture::telemetry(),
        ));
        $fallback = 9_007_199_254_740_992;
        $details = $provider->resolveIntegerValue('remote', $fallback, new EvaluationContext('user-1'));
        self::assertSame($fallback, $details->getValue());
        self::assertNull($details->getError());
        $missing = $provider->resolveIntegerValue('remote', $fallback, new EvaluationContext('user-1'));
        self::assertSame($fallback, $missing->getValue());
        self::assertNull($missing->getVariant());
        self::assertNotNull($missing->getError());
    }

    public function testRemoteExplicitNullIsNotTreatedAsMissingValue(): void
    {
        $transport = new FakeHttpTransport();
        $transport->responses = [
            new HttpResponse(204, [], ''),
            new HttpResponse(200, ['content-type' => 'application/json'], '{"key":"remote","value":null,"reason":"TARGETING_MATCH"}'),
        ];
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'remote', environment: 'test', endpoint: 'https://flags.example.test',
            mode: Mode::REMOTE_OFREP, httpTransport: $transport,
            telemetry: MetricsFixture::telemetry(),
        ));

        $details = $provider->resolveBooleanValue('remote', false, new EvaluationContext('user-1'));
        self::assertFalse($details->getValue());
        self::assertNotNull($details->getError());
    }

    public function testMalformedRemoteControlFieldsFailClosed(): void
    {
        $transport = new FakeHttpTransport();
        $transport->responses = [
            new HttpResponse(204, [], ''),
            new HttpResponse(200, ['content-type' => 'application/json'], '{"key":"remote","value":true,"metadata":"bad"}'),
            new HttpResponse(200, ['content-type' => 'application/json'], '{"key":"remote","value":true,"errorCode":{"bad":1}}'),
        ];
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'remote', environment: 'test', endpoint: 'https://flags.example.test',
            mode: Mode::REMOTE_OFREP, httpTransport: $transport,
            telemetry: MetricsFixture::telemetry(),
        ));

        $metadata = $provider->resolveBooleanValue('remote', false, new EvaluationContext('user-1'));
        self::assertFalse($metadata->getValue());
        self::assertNotNull($metadata->getError());
        $errorCode = $provider->resolveBooleanValue('remote', false, new EvaluationContext('user-1'));
        self::assertFalse($errorCode->getValue());
        self::assertNotNull($errorCode->getError());
    }

    public function testEvaluationMetricUsesFinalTypedResult(): void
    {
        $counter = $this->createMock(CounterInterface::class);
        $counter->expects(self::once())->method('add')->with(1, self::callback(
            static fn (array $attributes): bool => $attributes['gfeature.outcome'] === 'error'
                && $attributes['gfeature.error_code'] === 'TYPE_MISMATCH'
                && $attributes['feature_flag.result.variant'] === ''
        ));
        $collecting = MetricsFixture::telemetry();
        $sdk = $collecting->meterProvider->getMeter("gfeature-php");
        $meter = $this->createStub(MeterInterface::class);
        $collected = $sdk->createCounter('gfeature.evaluations');
        $evaluationCounter = $this->createStub(CounterInterface::class);
        $evaluationCounter->method('add')->willReturnCallback(static function ($value, $attributes) use ($collected, $counter): void {
            $collected->add($value, $attributes);
            if ($value > 0) $counter->add($value, $attributes);
        });
        $meter->method('createCounter')->willReturnCallback(fn (string $name): CounterInterface =>
            $name === 'gfeature.evaluations' ? $evaluationCounter : $sdk->createCounter($name)
        );
        $meters = $this->createStub(MeterProviderInterface::class);
        $meters->method('getMeter')->willReturn($meter);
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $snapshot['flags']['disabled']['variants']['zero'] = 0.5;
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot, telemetry: new TelemetryConfig(meterProvider: $meters, exportedPipelines: $collecting->exportedPipelines)));
        try {
            self::assertSame(42, $provider->resolveIntegerValue('disabled', 42)->getValue());
        } finally {
            $provider->shutdown();
        }
    }

    public function testInjectedTelemetryProvidersRemainApplicationOwned(): void
    {
        $ownership = (object) ['shutdowns' => 0];
        $tracerProvider = new class($ownership) implements TracerProviderInterface {
            public function __construct(public object $ownership) {}
            public function getTracer(string $name, ?string $version = null, ?string $schemaUrl = null, iterable $attributes = []): TracerInterface
            {
                return Globals::tracerProvider()->getTracer($name, $version, $schemaUrl, $attributes);
            }
            public function shutdown(): void { ++$this->ownership->shutdowns; }
        };
        $collecting = MetricsFixture::telemetry();
        $meterProvider = new class($ownership, $collecting->meterProvider) implements MeterProviderInterface {
            public function __construct(public object $ownership, public MeterProviderInterface $sdk) {}
            public function getMeter(string $name, ?string $version = null, ?string $schemaUrl = null, iterable $attributes = []): MeterInterface
            {
                return $this->sdk->getMeter($name, $version, $schemaUrl, $attributes);
            }
            public function shutdown(): void { ++$this->ownership->shutdowns; }
        };
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $provider = new GFeatureProvider(MetricsFixture::config('conformance', 'test', initialSnapshot: $snapshot, telemetry: new TelemetryConfig(tracerProvider: $tracerProvider, meterProvider: $meterProvider, exportedPipelines: $collecting->exportedPipelines)));
        $provider->resolveBooleanValue('rollout', false, new EvaluationContext('user-3'));
        $provider->shutdown();
        self::assertSame(0, $ownership->shutdowns);
    }

    public function testTrackingUsesNormalizedContextAndApplicationHandler(): void
    {
        $snapshot = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $captured = null;
        $provider = new GFeatureProvider(MetricsFixture::config(
            project: 'conformance',
            environment: 'test',
            initialSnapshot: $snapshot,
            trackingHandler: function (TrackingEvent $event) use (&$captured): void { $captured = $event; },
            telemetry: MetricsFixture::telemetry(),
        ));
        $provider->track(
            'checkout',
            new EvaluationContext('user-7', new Attributes(['plan' => 'pro'])),
            12.5,
            ['currency' => 'SGD'],
        );

        self::assertInstanceOf(TrackingEvent::class, $captured);
        self::assertSame('checkout', $captured->name);
        self::assertSame('user-7', $captured->targetingKey);
        self::assertSame('pro', $captured->context['plan']);
        self::assertSame(12.5, $captured->value);
        self::assertSame('SGD', $captured->attributes['currency']);
        $provider->track('invalid', value: NAN);
        self::assertSame('checkout', $captured->name);
        self::assertSame('track', $provider->diagnostics()->lastErrorOperation);
    }
}
