<?php

declare(strict_types=1);

namespace GFeature\Tests;

use DateTimeImmutable;
use GFeature\Integrity;
use GFeature\HttpResponse;
use GFeature\Revision;
use GFeature\Snapshot;
use GFeature\SnapshotValidator;
use GFeature\Transport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConformanceTest extends TestCase
{
    public function testWireMapsRejectListsAndAcceptNumericObjectKeys(): void
    {
        $flag = (object) ['key' => '0', 'type' => 'string', 'enabled' => true,
            'offVariant' => 'B', 'variants' => (object) ['B' => 'B'], 'metadata' => (object) []];
        $valid = ['schemaVersion' => 1, 'evaluatorVersion' => 1, 'revision' => 1,
            'project' => 'shop', 'environment' => 'test', 'flags' => (object) ['0' => $flag],
            'segments' => (object) ['0' => (object) ['key' => '0', 'included' => ['buyer']]]];
        self::assertSame('B', Snapshot::fromJson(json_encode($valid, JSON_THROW_ON_ERROR))->evaluate('0', '', [])->variant);
        foreach (['segments', 'flags', 'metadata'] as $field) {
            $bad = $valid;
            if ($field === 'metadata') {
                $bad['flags'] = (object) ['0' => (object) array_merge((array) $flag, ['metadata' => []])];
            } else {
                $bad[$field] = array_values((array) $bad[$field]);
            }
            try {
                Snapshot::fromJson(json_encode($bad, JSON_THROW_ON_ERROR));
                self::fail("accepted a JSON list for {$field}");
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString("{$field} must be a JSON object", $error->getMessage());
            }
        }
    }

    public function testPercentageMustBeAJsonArray(): void
    {
        $snapshot = '{"schemaVersion":1,"evaluatorVersion":1,"revision":1,"project":"shop","environment":"test",
            "flags":{"checkout":{"key":"checkout","type":"string","enabled":true,"offVariant":"A",
            "variants":{"A":"old","B":"new"},"rules":[{"id":"offer","percentage":[{"variant":"B","weight":10000}]}]}}}';
        $allocation = '{"variant":"B","weight":10000}';
        $result = Snapshot::fromJson($snapshot)->evaluate('checkout', 'old', ['targetingKey' => 'buyer']);
        self::assertSame('B', $result->variant);
        foreach (['0', 'treatment'] as $key) {
            $invalid = str_replace('[' . $allocation . ']', '{"' . $key . '":' . $allocation . '}', $snapshot);
            try {
                Snapshot::fromJson($invalid);
                self::fail('accepted a percentage object');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('percentage must be a JSON array', $error->getMessage());
            }
        }
    }

    public function testTargetListsAndPrerequisitesRequireWireArrays(): void
    {
        $json = '{"schemaVersion":1,"evaluatorVersion":1,"revision":1,"project":"shop","environment":"test",
            "segments":{"buyers":{"key":"buyers","included":["buyer"],"excluded":["guest"]}},
            "flags":{"gate":{"key":"gate","type":"boolean","enabled":true,"offVariant":"on","variants":{"on":true}},
            "checkout":{"key":"checkout","type":"string","enabled":true,"offVariant":"A","variants":{"A":"old","B":"new"},
            "prerequisites":[{"flagKey":"gate","variant":"on"}],"rules":[{"id":"offer","segment":"buyers","serve":{"variant":"B"}}]}}}';
        self::assertSame('B', Snapshot::fromJson($json)->evaluate('checkout', 'old', ['targetingKey' => 'buyer'])->variant);
        foreach (['"buyer"' => 'included', '"guest"' => 'excluded', '{"flagKey":"gate","variant":"on"}' => 'prerequisites'] as $value => $field) {
            foreach (['0', 'member'] as $key) {
                $invalid = str_replace('[' . $value . ']', '{"' . $key . '":' . $value . '}', $json);
                try {
                    Snapshot::fromJson($invalid);
                    self::fail("accepted a JSON object for {$field}");
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString("{$field} must be a JSON array", $error->getMessage());
                }
            }
        }
    }

    public function testSharedEvaluatorVectors(): void
    {
        $payload = file_get_contents(dirname(__DIR__) . '/testdata/evaluator-v1/vectors.json');
        self::assertIsString($payload);
        $wire = json_decode($payload, flags: JSON_THROW_ON_ERROR);
        $cases = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['cases'];
        $snapshot = Snapshot::fromJson(json_encode($wire->snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($cases as $index => $case) {
            $context = (array) $wire->cases[$index]->context;
            $result = $snapshot->evaluate($case['flagKey'], $case['defaultValue'], $context, new DateTimeImmutable($case['now']));
            self::assertSame($case['expected']['value'], $result->value, $case['name']);
            self::assertSame($case['expected']['variant'] ?? null, $result->variant, $case['name']);
            self::assertSame($case['expected']['reason'], $result->reason, $case['name']);
            self::assertSame($case['expected']['errorCode'] ?? '', $result->errorCode, $case['name']);
            self::assertSame($case['expected']['ruleId'] ?? null, $result->metadata['gfeature.rule_id'] ?? null, $case['name']);
        }
    }

    public function testSegmentOperandsKeepTheirJsonShapeAcrossReadsAndRefreshes(): void
    {
        $source = [
            'schemaVersion' => 1, 'evaluatorVersion' => 1, 'project' => 'demo', 'environment' => 'test', 'revision' => 1,
            'segments' => ['eligible' => ['key' => 'eligible', 'conditions' => [
                ['attribute' => 'profile', 'operator' => 'equals', 'value' => (object) []],
            ]]],
            'flags' => ['checkout' => ['key' => 'checkout', 'type' => 'boolean', 'enabled' => true,
                'offVariant' => 'off', 'variants' => ['off' => false, 'on' => true],
                'rules' => [['id' => 'experiment', 'segment' => 'eligible', 'serve' => ['variant' => 'on']]],
            ]],
        ];
        $snapshot = new Snapshot($source);
        $copy = $snapshot->data();
        $copy['segments']['eligible']['conditions'][0]['value']->tier = 'pro';
        self::assertTrue($snapshot->evaluate('checkout', false, ['profile' => (object) []])->value);
        self::assertFalse($snapshot->evaluate('checkout', false, ['profile' => []])->value);
        self::assertSame([], Revision::changedFlags($snapshot, Snapshot::fromJson($snapshot->toJson())));
        $source['segments']['eligible']['conditions'][0]['value'] = [];
        self::assertSame(['checkout'], Revision::changedFlags($snapshot, new Snapshot($source)));
    }

    public function testSharedIntegrityVector(): void
    {
        $vector = self::json('/testdata/integrity-v1/vector.json');
        $seed = base64_decode($vector['seedBase64'], true);
        self::assertIsString($seed);
        $sealed = Integrity::seal($vector['snapshot'], $vector['keyId'], $seed);
        self::assertSame($vector['expectedChecksum'], $sealed['integrity']['checksum']);
        self::assertSame($vector['expectedSignature'], $sealed['integrity']['signature']);
        $keyPair = sodium_crypto_sign_seed_keypair($seed);
        (new Snapshot($sealed))->verify([$vector['keyId'] => sodium_crypto_sign_publickey($keyPair)], true);
    }

    public function testNumericVariantNamesRemainObjectKeysWhenSealed(): void
    {
        $source = self::json('/testdata/integrity-v1/vector.json')['snapshot'];
        $source['flags']['enabled']['offVariant'] = '0';
        $source['flags']['enabled']['variants'] = [false, true];
        $snapshot = new Snapshot($source);
        $sealed = Integrity::seal($snapshot->data());
        $wire = json_encode($sealed, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, json_decode($wire)->flags->enabled->variants);
        $restored = Snapshot::fromJson($wire);
        $restored->verify([], false);
        self::assertSame('0', $restored->evaluate('enabled', true)->variant);
    }

    public function testSignedNumericVariantIsBoundToTheEvaluatedValue(): void
    {
        $source = self::json('/testdata/integrity-v1/vector.json')['snapshot'];
        $source['flags']['quota'] = ['key' => 'quota', 'type' => 'number', 'enabled' => true,
            'offVariant' => 'base', 'variants' => ['base' => 1]];
        $pair = sodium_crypto_sign_keypair();
        $sealed = Integrity::seal($source, 'primary', sodium_crypto_sign_secretkey($pair));
        $keys = ['primary' => sodium_crypto_sign_publickey($pair)];
        $wire = json_encode($sealed, JSON_THROW_ON_ERROR);
        Snapshot::fromJson($wire)->verify($keys, true);
        $changed = str_replace('"base":1', '"base":1000000.0', $wire);
        $this->expectException(InvalidArgumentException::class);
        Snapshot::fromJson($changed)->verify($keys, true);
    }

    public function testSeparateWireDocumentCannotAuthenticateDifferentFlags(): void
    {
        $vector = self::json('/testdata/integrity-v1/vector.json');
        $seed = base64_decode($vector['seedBase64'], true);
        self::assertIsString($seed);
        $sealed = Integrity::seal($vector['snapshot'], $vector['keyId'], $seed);
        $wire = json_decode(json_encode($sealed, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $sealed['flags']['enabled']['variants']['off'] = true;
        $this->expectException(InvalidArgumentException::class);
        new Snapshot($sealed, $wire);
    }

    public function testCanonicalNumbersUseShortestBinary64RegardlessOfIniPrecision(): void
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            self::assertSame('[1,1000000,1.23456789012345,0.000001,1e-7,0]',
                \GFeature\Jcs::encode([1.0, 1000000.0, 1.23456789012345, 1e-6, 1e-7, -0.0]));
            self::assertSame('3', ini_get('serialize_precision'));
        } finally {
            if ($previous !== false) ini_set('serialize_precision', $previous);
        }
    }

    public function testSignedSnapshotCacheSerializationPreservesOriginalDocument(): void
    {
        $fixture = file_get_contents(dirname(__DIR__) . '/testdata/integrity-v1/cache-roundtrip.json');
        self::assertIsString($fixture);
        $vector = json_decode($fixture, true, flags: JSON_THROW_ON_ERROR);
        $document = json_decode($fixture, false, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($vector);
        self::assertIsObject($document);
        $seed = base64_decode($vector['seedBase64'], true);
        self::assertIsString($seed);
        $trusted = [$vector['keyId'] => sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))];
        $source = json_encode($document->snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $snapshot = Snapshot::fromJson($source);
        $snapshot->verify($trusted, true);
        $payload = $snapshot->toJson();
        $serialized = json_decode($payload, false, flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($serialized->segments);
        self::assertSame([], $serialized->flags->enabled->rules);
        Snapshot::fromJson($payload)->verify($trusted, true);
    }

    public function testSharedRevisionVector(): void
    {
        $vector = self::json('/testdata/revision-v1/vector.json');
        $current = new Snapshot($vector['current']);
        $next = new Snapshot($vector['next']);
        self::assertSame($vector['expectedChanged'], Revision::changedFlags($current, $next));
    }

    public function testMalformedScalarTypesAreRejected(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['revision'] = '42';
        $this->expectException(InvalidArgumentException::class);
        new Snapshot($source);
    }

    public function testNonInteroperableIntegersAreRejected(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['revision'] = 9_007_199_254_740_992;
        try {
            new Snapshot($source);
            self::fail('unsafe revision was accepted');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('revision', $error->getMessage());
        }
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['flags']['disabled']['variants']['one'] = 9_007_199_254_740_992;
        $this->expectException(InvalidArgumentException::class);
        new Snapshot($source);
    }

    public function testCircularAndDeepJsonValuesAreRejected(): void
    {
        $circular = [];
        $circular['self'] = &$circular;
        self::assertFalse(SnapshotValidator::validJson($circular));

        $deep = null;
        for ($index = 0; $index < 130; ++$index) {
            $deep = [$deep];
        }
        self::assertFalse(SnapshotValidator::validJson($deep));
        self::assertFalse(SnapshotValidator::validJson("\xED\xA0\x80"));
    }

    public function testRawSnapshotRejectsUnpairedUnicodeSurrogate(): void
    {
        $this->expectException(\JsonException::class);
        Snapshot::fromJson('{"project":"\ud800"}');
    }

    public function testTransportRejectsAmbiguousJsonResponses(): void
    {
        foreach ([
            '{"key":"first","key":"last"}',
            '[]',
            '{"value":' . str_repeat('[', 129) . '0' . str_repeat(']', 129) . '}',
        ] as $payload) {
            try {
                Transport::parseObject(new HttpResponse(200, [], $payload));
                self::fail('ambiguous JSON response was accepted');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testInvalidCalendarDateIsRejected(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['generatedAt'] = '2026-02-30T00:00:00Z';
        $this->expectException(InvalidArgumentException::class);
        new Snapshot($source);
    }

    public function testFutureGeneratedTimeIsRejected(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['generatedAt'] = (new DateTimeImmutable('+10 minutes'))->format(DATE_RFC3339);
        $this->expectExceptionMessage('too far in the future');
        new Snapshot($source);
    }

    public function testSignedSnapshotRequiresGeneratedTime(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['integrity'] = ['signature' => 'AA=='];
        $this->expectExceptionMessage('signed snapshot requires generated at');
        new Snapshot($source);
    }

    public function testUnknownAndDuplicateFieldsAreRejected(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['unknown'] = true;
        try {
            new Snapshot($source);
            self::fail('unknown field was accepted');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('unknown field', $error->getMessage());
        }

        $payload = json_encode(self::json('/testdata/evaluator-v1/vectors.json')['snapshot'], JSON_THROW_ON_ERROR);
        $duplicate = str_replace('"project":"conformance"', '"project":"other","project":"conformance"', $payload);
        $this->expectException(InvalidArgumentException::class);
        Snapshot::fromJson($duplicate);
    }

    public function testFetchedJsonObjectShapeSurvivesVerificationAndSerialization(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['flags']['empty-object'] = [
            'key' => 'empty-object',
            'type' => 'object',
            'enabled' => true,
            'offVariant' => 'value',
            'variants' => ['value' => (object) []],
        ];
        $document = json_decode(json_encode($source, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($document);
        $source['integrity'] = [
            'algorithm' => 'sha256',
            'canonicalization' => 'JCS',
            'checksum' => hash('sha256', Integrity::canonicalPayload($document)),
        ];
        $snapshot = Snapshot::fromJson(json_encode($source, JSON_THROW_ON_ERROR));
        $snapshot->verify([], false);
        $roundTrip = json_decode($snapshot->toJson(), false, flags: JSON_THROW_ON_ERROR);

        self::assertIsObject($roundTrip->flags->{'empty-object'}->variants->value);
    }

    public function testVeryLongPrerequisiteChainStopsAtProtocolDepth(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $flags = [];
        for ($index = 0; $index < 4096; ++$index) {
            $key = "flag-{$index}";
            $flags[$key] = [
                'key' => $key,
                'type' => 'boolean',
                'enabled' => true,
                'offVariant' => 'off',
                'variants' => ['off' => false],
            ];
            if ($index + 1 < 4096) {
                $flags[$key]['prerequisites'] = [[
                    'flagKey' => 'flag-' . ($index + 1),
                    'variant' => 'off',
                ]];
            }
        }
        $source['flags'] = $flags;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('prerequisite chain exceeds maximum depth');
        new Snapshot($source);
    }

    public function testHighSharedPrerequisiteDagUsesCompletedMemo(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $flags = [
            'a-0' => self::booleanFlag('a-0'),
            'b-0' => self::booleanFlag('b-0'),
        ];
        for ($level = 1; $level <= 22; ++$level) {
            $dependencies = ["a-" . ($level - 1), "b-" . ($level - 1)];
            $flags["a-{$level}"] = self::booleanFlag("a-{$level}", $dependencies);
            $flags["b-{$level}"] = self::booleanFlag("b-{$level}", $dependencies);
        }
        $source['flags'] = $flags;
        $snapshot = new Snapshot($source);

        $started = hrtime(true);
        $result = $snapshot->evaluate('a-22', false);
        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
        self::assertTrue($result->value);
        self::assertSame('on', $result->variant);
    }

    public function testProgrammaticSnapshotRejectsSharedObjectGraphOverNodeBudget(): void
    {
        $shared = [0];
        for ($level = 0; $level < 17; ++$level) {
            $shared = [$shared, $shared];
        }
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['flags']['large-object'] = [
            'key' => 'large-object',
            'type' => 'object',
            'enabled' => true,
            'offVariant' => 'value',
            'variants' => ['value' => $shared],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON node');
        new Snapshot($source);
    }

    public function testRepeatedSegmentRulesHaveBoundedEvaluationWork(): void
    {
        $source = self::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['segments']['heavy'] = [
            'key' => 'heavy',
            'conditions' => array_fill(0, 4_000, [
                'attribute' => 'segment', 'operator' => 'equals', 'value' => true,
            ]),
        ];
        $flag = self::booleanFlag('segment-heavy');
        $flag['rules'] = [];
        for ($index = 0; $index < 4_000; ++$index) {
            $flag['rules'][] = [
                'id' => "rule-{$index}",
                'segment' => 'heavy',
                'conditions' => [[
                    'attribute' => 'rule', 'operator' => 'equals', 'value' => true,
                ]],
                'serve' => ['variant' => 'on'],
            ];
        }
        $source['flags']['segment-heavy'] = $flag;
        $snapshot = new Snapshot($source);

        $started = hrtime(true);
        $result = $snapshot->evaluate('segment-heavy', false, ['segment' => true, 'rule' => false]);

        self::assertSame('on', $result->variant);
        self::assertLessThan(500_000_000, hrtime(true) - $started);
    }

    /**
     * @param list<string> $dependencies
     * @return array<string, mixed>
     */
    private static function booleanFlag(string $key, array $dependencies = []): array
    {
        $flag = [
            'key' => $key,
            'type' => 'boolean',
            'enabled' => true,
            'offVariant' => 'on',
            'variants' => ['on' => true],
        ];
        if ($dependencies !== []) {
            $flag['prerequisites'] = array_map(
                static fn (string $dependency): array => ['flagKey' => $dependency, 'variant' => 'on'],
                $dependencies,
            );
        }

        return $flag;
    }

    /** @return array<string, mixed> */
    public static function json(string $path): array
    {
        $payload = file_get_contents(dirname(__DIR__) . $path);
        self::assertIsString($payload);
        $value = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($value);

        return $value;
    }
}
