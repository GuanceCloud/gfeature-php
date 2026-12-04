<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\TelemetryConfig;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;

final class MetricsFixture
{
    public static function config(mixed ...$options): Config
    {
        $options['telemetry'] ??= self::telemetry();
        return new Config(...$options);
    }

    public static function telemetry(): TelemetryConfig
    {
        $sink = new InMemoryExporter();
        $reader = new ExportingReader($sink);
        $meters = MeterProvider::builder()->addReader($reader)->build();
        return new TelemetryConfig(meterProvider: $meters, exportedPipelines: static function () use ($reader, $sink): array {
            $reader->collect();
            $ids = [];
            foreach ($sink->collect(true) as $metric) {
                if ($metric->name !== 'gfeature.evaluations') {
                    continue;
                }
                foreach ($metric->data->dataPoints as $point) {
                    $id = $point->attributes->get('gfeature.pipeline.id');
                    if (is_string($id)) $ids[] = $id;
                }
            }
            return $ids;
        });
    }
}
