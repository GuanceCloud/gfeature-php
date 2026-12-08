<?php

declare(strict_types=1);

namespace GFeature;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Throwable;

final class Telemetry
{
    public readonly bool $enabled;
    public readonly bool $metricsConfigured;
    private \OpenTelemetry\API\Logs\LoggerInterface $logs;
    /** @var array<non-empty-string, bool|float|int|string> */
    private array $base;
    private const METRIC_KEYS = ['gfeature.flag_version', 'gfeature.snapshot_revision', 'gfeature.source', 'gfeature.rule_id'];
    private const EVENT_KEYS = ['gfeature.override', 'gfeature.prerequisite_flag', 'gfeature.prerequisite_variant',
        'gfeature.evaluation_reason', 'gfeature.snapshot_age_ms'];
    /** @var array<string, true> */
    private array $metricKeys;
    private TracerInterface $tracer;
    private ?DataKitMetrics $direct;
    private CounterInterface|DataKitInstrument $evaluations;
    private HistogramInterface|DataKitInstrument $evaluationDuration;
    private CounterInterface|DataKitInstrument $refreshes;
    private HistogramInterface|DataKitInstrument $refreshDuration;
    private CounterInterface|DataKitInstrument $healthChecks;
    private HistogramInterface|DataKitInstrument $healthDuration;
    private CounterInterface|DataKitInstrument $sseConnections;
    private CounterInterface|DataKitInstrument $sseEvents;
    private CounterInterface|DataKitInstrument $hooks;
    private CounterInterface|DataKitInstrument $tracking;

    public function __construct(Config $config)
    {
        $telemetry = $config->telemetry ?? new TelemetryConfig();
        $this->metricKeys = array_fill_keys(array_merge(self::METRIC_KEYS, $telemetry->metricMetadataKeys), true);
        $this->enabled = !$telemetry->disabled;
        $this->logs = Globals::loggerProvider()->getLogger('gfeature-php', Version::VERSION);
        $this->base = [
            'gfeature.project' => $config->project,
            'gfeature.environment' => $config->environment,
            'gfeature.mode' => $config->mode->value,
            'feature_flag.provider.name' => 'gfeature',
        ];
        $tracerProvider = $telemetry->tracerProvider ?? Globals::tracerProvider();
        $meterProvider = $telemetry->meterProvider ?? Globals::meterProvider();
        $this->tracer = $tracerProvider->getTracer('gfeature-php', Version::VERSION);
        $this->direct = $this->enabled ? DataKitMetrics::configured($config->logger) : null;
        $this->metricsConfigured = $this->enabled && ($this->direct !== null || $telemetry->meterProvider !== null || self::datawayMetricsConfigured());
        $meter = $this->direct ?? $meterProvider->getMeter('gfeature-php', Version::VERSION);
        $this->evaluations = $meter->createCounter('gfeature.evaluations');
        $this->evaluationDuration = $meter->createHistogram('gfeature.evaluation.duration', 'ms');
        $this->refreshes = $meter->createCounter('gfeature.snapshot.refreshes');
        $this->refreshDuration = $meter->createHistogram('gfeature.snapshot.refresh.duration', 'ms');
        $this->healthChecks = $meter->createCounter('gfeature.center.health_checks');
        $this->healthDuration = $meter->createHistogram('gfeature.center.health_check.duration', 'ms');
        $this->sseConnections = $meter->createCounter('gfeature.sse.connections');
        $this->sseEvents = $meter->createCounter('gfeature.sse.events');
        $this->hooks = $meter->createCounter('gfeature.hook.invocations');
        $this->tracking = $meter->createCounter('gfeature.tracking.events');
    }

    private static function datawayMetricsConfigured(): bool
    {
        $protocol = getenv('OTEL_EXPORTER_OTLP_METRICS_PROTOCOL') ?: getenv('OTEL_EXPORTER_OTLP_PROTOCOL');
        if (strtolower((string) getenv('OTEL_SDK_DISABLED')) === 'true' || ($protocol && $protocol !== 'http/protobuf')) return false;
        $exporter = getenv('OTEL_METRICS_EXPORTER') ?: 'otlp';
        $endpoint = getenv('OTEL_EXPORTER_OTLP_METRICS_ENDPOINT') ?: rtrim((string) getenv('OTEL_EXPORTER_OTLP_ENDPOINT'), '/') . '/v1/metrics';
        $headers = getenv('OTEL_EXPORTER_OTLP_METRICS_HEADERS') ?: (string) getenv('OTEL_EXPORTER_OTLP_HEADERS');
        $url = parse_url($endpoint);
        return $exporter === 'otlp' && is_array($url) && in_array($url['scheme'] ?? '', ['http', 'https'], true)
            && !empty($url['host']) && ($url['path'] ?? '') === '/otel/v1/metrics'
            && preg_match('/(?:^|,)\s*x-token=[^,\s]+/i', $headers) === 1
            && preg_match('/(?:^|,)\s*to-headless=true\s*(?:,|$)/i', $headers) === 1;
    }

    public function flushMetrics(): void
    {
        $this->direct?->flush();
    }

    public function evaluation(string $flagKey, callable $operation, mixed $defaultValue = null, ?int $started = null): Resolution
    {
        if (!$this->enabled || ($started === null && DecisionRead::current($flagKey) !== null)) {
            return $operation();
        }
        $attributes = $this->attributes(['gfeature.flag_key' => $flagKey, 'feature_flag.key' => $flagKey]);
        $started ??= hrtime(true);
        $startTime = (int) (microtime(true) * 1_000_000_000) - (hrtime(true) - $started);
        $span = $this->tracer->spanBuilder('gfeature.evaluate')->setStartTimestamp($startTime)->setAttributes($attributes)->startSpan();
        $scope = $span->activate();
        try {
            $resolution = $operation();
            return $resolution;
        } finally {
            $resolution ??= Resolution::error($defaultValue, 'GENERAL', 'evaluation failed');
            $result = $this->attributes($attributes + [
                'gfeature.outcome' => $resolution->errorCode === '' ? 'success' : 'error',
                'gfeature.reason' => $resolution->reason,
                'gfeature.error_code' => $resolution->errorCode,
                'feature_flag.result.reason' => $resolution->reason,
                'feature_flag.result.variant' => $resolution->variant ?? '',
                'error.type' => $resolution->errorCode,
            ]);
            if ($resolution->errorCode !== '') {
                if (is_bool($resolution->value)) {
                    $result['gfeature.fallback_boolean'] = $resolution->value;
                }
                $fallback = $resolution->metadata['gfeature.fallback_variant'] ?? null;
                if (is_string($fallback)) {
                    $result['gfeature.fallback_variant'] = $fallback;
                }
            }
            $metricAttrs = $result;
            foreach ($resolution->metadata as $key => $value) {
                if ($resolution->errorCode !== '' && $key === 'gfeature.fallback_variant') {
                    continue;
                }
                $name = self::metadataName((string) $key);
                $result[$name] = $value;
                if (isset($this->metricKeys[$key]) && (!is_string($value) || strlen($value) <= 512)) {
                    $metricAttrs[$name] = $value;
                }
            }
            $this->evaluations->add(1, $metricAttrs);
            $this->evaluationDuration->record((hrtime(true) - $started) / 1_000_000, $metricAttrs);
            $this->logs->logRecordBuilder()->setBody('gfeature.evaluate')
                ->setSeverityNumber(\OpenTelemetry\API\Logs\Severity::INFO)->setAttributes($result)->emit();
            $span->setAttributes($result);
            if ($resolution->errorCode !== '') {
                $span->setStatus(StatusCode::STATUS_ERROR, $resolution->errorMessage);
            }

            $scope->detach();
            $span->end();
        }
    }

    /** @return non-empty-string */
    private static function metadataName(string $key): string
    {
        if (in_array($key, self::METRIC_KEYS, true) || in_array($key, self::EVENT_KEYS, true)) {
            return str_replace('.', '_', $key);
        }
        return 'gfeature_meta_' . preg_replace_callback('/[^a-z0-9]/', static fn(array $m): string => '_' . bin2hex($m[0]), $key);
    }

    /** @param non-empty-string $name */
    public function operation(string $name, callable $operation): mixed
    {
        if (!$this->enabled) {
            return $operation();
        }
        $started = hrtime(true);
        $span = $this->tracer->spanBuilder($name)->setSpanKind(SpanKind::KIND_CLIENT)->setAttributes($this->base)->startSpan();
        $scope = $span->activate();
        $error = null;
        try {
            return $operation();
        } catch (Throwable $caught) {
            $error = $caught;
            throw $caught;
        } finally {
            $attributes = $this->attributes(['gfeature.outcome' => $error === null ? 'success' : 'error']);
            $duration = (hrtime(true) - $started) / 1_000_000;
            if ($name === 'gfeature.snapshot.refresh') {
                $this->refreshes->add(1, $attributes);
                $this->refreshDuration->record($duration, $attributes);
            } elseif ($name === 'gfeature.center.health_check') {
                $this->healthChecks->add(1, $attributes);
                $this->healthDuration->record($duration, $attributes);
            } elseif ($name === 'gfeature.sse.connect') {
                $this->sseConnections->add(1, $attributes);
            }
            if ($error !== null) {
                $span->recordException($error);
                $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
            }
            $scope->detach();
            $span->end();
        }
    }

    /** @param array<string, string> $headers */
    public function inject(array &$headers): void
    {
        if ($this->enabled) {
            Globals::propagator()->inject($headers);
        }
    }

    public function recordSseEvent(string $type): void
    {
        if ($this->enabled) {
            $label = $type === 'snapshot' ? 'snapshot' : 'other';
            $this->sseEvents->add(1, $this->attributes(['gfeature.sse.event_type' => $label]));
        }
    }

    public function recordHook(string $stage, string $flagKey, ?Throwable $error = null): void
    {
        if ($this->enabled) {
            $this->hooks->add(1, $this->attributes(['gfeature.hook.stage' => $stage, 'gfeature.flag_key' => $flagKey]));
        }
    }

    public function recordTracking(string $name, ?Throwable $error = null): void
    {
        if ($this->enabled) {
            $this->tracking->add(1, $this->attributes(['gfeature.tracking.name' => $name, 'gfeature.outcome' => $error === null ? 'success' : 'error']));
        }
    }

    /**
     * @param array<non-empty-string, bool|float|int|string> $extra
     * @return array<non-empty-string, bool|float|int|string>
     */
    private function attributes(array $extra): array
    {
        return $this->base + $extra;
    }
}
