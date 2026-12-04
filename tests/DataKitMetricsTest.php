<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\DataKitMetrics;
use GFeature\HttpResponse;
use GFeature\HttpTransport;
use PHPUnit\Framework\TestCase;

final class DataKitMetricsTest extends TestCase
{
    public function testIntervalCountsHistogramAndRequestTeardown(): void
    {
        $fixture = json_decode(file_get_contents(dirname(__DIR__) . '/testdata/datakit-metrics/delta.json'), true, flags: JSON_THROW_ON_ERROR);
        $http = new class implements HttpTransport {
            public array $batches = [];
            public function request(string $method, string $url, array $headers, ?string $body, float $timeoutMs, int $maxBytes): HttpResponse
            {
                $this->batches[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                return new HttpResponse(503, [], '');
            }
            public function openStream(string $url, array $headers, float $timeoutMs): mixed
            {
                throw new \LogicException();
            }
        };
        $meter = new DataKitMetrics('http://localhost/v1/write/metric', $http, null);
        $name = 'gfeature.evaluation.duration';
        $tags = ['feature_flag.result.variant' => 'blue'];
        foreach ($fixture['windows'] as $i => $count) {
            for ($j = 0; $j < $count; $j++) $meter->observe('gfeature.evaluations', 1, $tags, false);
            if ($i === 0) {
                foreach ($fixture['durations'] as $value) $meter->observe($name, $value, $tags, true);
                $meter->flush();
            }
        }
        unset($meter);
        self::assertCount(2, $http->batches);
        $buckets = [];
        foreach ($http->batches as $i => $batch) {
            self::assertSame($fixture['windows'][$i], $batch[0]['fields']['gfeature.evaluations']);
            foreach ($batch as $point) {
                self::assertSame('otel_service', $point['measurement']);
                self::assertSame('blue', $point['tags']['feature_flag_result_variant']);
                self::assertSame('delta', $point['tags']['__temporality']);
                if (isset($point['tags']['le'])) $buckets[$point['tags']['le']] = $point['fields'][$name . '_bucket'];
            }
        }
        foreach ($fixture['summary'] as $k => $value) self::assertSame($value, $http->batches[0][1]['fields'][$name . '_' . $k]);
        self::assertSame($fixture['buckets'], $buckets);
    }
}
