<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\Mode;
use GFeature\OfrepClient;
use GFeature\Snapshot;
use GFeature\Telemetry;
use GFeature\TelemetryConfig;
use GFeature\Transport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EvaluatorRolloutTest extends TestCase
{
    private const FIXTURE = '/testdata/evaluator-rollout/';

    public function testInvalidRolloutFields(): void
    {
        $root = dirname(__DIR__) . self::FIXTURE;
        $payload = (string) file_get_contents($root . 'snapshot.json');
        $vectors = json_decode((string) file_get_contents($root . 'invalid-rules.json'), false, flags: JSON_THROW_ON_ERROR);
        foreach ($vectors->cases as $case) {
            $candidate = json_decode($payload, false, flags: JSON_THROW_ON_ERROR);
            $rule = $candidate->flags->{'omitted-exposure'}->rules[0];
            foreach ($case->fields as $key => $value) {
                $rule->{$key} = $value;
            }
            try {
                Snapshot::fromJson(json_encode($candidate, JSON_THROW_ON_ERROR));
                self::fail('Accepted invalid rule: ' . $case->name);
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage(), $case->name);
            }
        }
    }

    public function testLocalAndRemoteRolloutVectors(): void
    {
        $root = dirname(__DIR__) . self::FIXTURE;
        $payload = (string) file_get_contents($root . 'snapshot.json');
        $snapshot = Snapshot::fromJson($payload);
        $vectors = json_decode((string) file_get_contents($root . 'vectors.json'), false, flags: JSON_THROW_ON_ERROR);
        $endpoint = getenv('GFEATURE_TEST_OFREP_ENDPOINT');
        $remote = null;
        if ($endpoint !== false && $endpoint !== '') {
            $config = new Config(
                project: $snapshot->project(), environment: $snapshot->environment(),
                endpoint: $endpoint, mode: Mode::REMOTE_OFREP,
                telemetry: new TelemetryConfig(disabled: true),
            );
            $telemetry = new Telemetry($config);
            $remote = new OfrepClient($config, new Transport($config, $telemetry), $telemetry);
        }
        foreach ($vectors->cases as $case) {
            $context = (array) $case->context;
            $result = $snapshot->evaluate($case->flagKey, 'fallback', $context);
            $expected = $case->expected;
            self::assertSame('', $result->errorCode, $case->name);
            self::assertSame($expected->value, $result->value, $case->name);
            self::assertSame($expected->variant, $result->variant, $case->name);
            self::assertSame($expected->reason, $result->reason, $case->name);
            self::assertSame($expected->ruleId ?? null, $result->metadata['gfeature.rule_id'] ?? null, $case->name);
            self::assertSame($expected->override ?? null, $result->metadata['gfeature.override'] ?? null, $case->name);
            self::assertSame($expected->prerequisiteFlag ?? null, $result->metadata['gfeature.prerequisite_flag'] ?? null, $case->name);
            self::assertSame($snapshot->revision(), $result->metadata['gfeature.snapshot_revision'], $case->name);
            if ($remote !== null && isset($context['targetingKey'])) {
                $actual = $remote->evaluate($case->flagKey, 'fallback', $context);
                $wireExpected = clone $result;
                $wireExpected->reason = $expected->ofrepReason ?? $result->reason;
                self::assertEquals($wireExpected, $actual, $case->name);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("unsupported snapshot schema version");
        Snapshot::fromJson(str_replace('"schemaVersion": 1', '"schemaVersion": 2', $payload));
    }
}
