<?php

declare(strict_types=1);

namespace GFeature;

use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;

final class TelemetryConfig
{
    public function __construct(
        public readonly bool $disabled = false,
        public readonly ?TracerProviderInterface $tracerProvider = null,
        public readonly ?MeterProviderInterface $meterProvider = null,
        /** @var (\Closure(): list<string>)|null Deprecated compatibility option, ignored by the provider. */
        public readonly ?\Closure $exportedPipelines = null,
        /** @var list<string> Additional original metadata keys to use as metric dimensions. */
        public readonly array $metricMetadataKeys = [],
    ) {
    }
}
