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
    /** @var array<non-empty-string, bool|float|int|string> */
    private array $base;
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
        $this->enabled = !$telemetry->disabled;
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

    public function flushMetrics(): void
    {
        $this->direct?->flush();
    }

    public function evaluation(string $flagKey, callable $operation): Resolution
    {
        if (!$this->enabled) {
            return $operation();
        }
        $attributes = $this->attributes(['gfeature.flag_key' => $flagKey, 'feature_flag.key' => $flagKey]);
        $started = hrtime(true);
        $span = $this->tracer->spanBuilder('gfeature.evaluate')->setAttributes($attributes)->startSpan();
        $scope = $span->activate();
        try {
            $resolution = $operation();
            $result = $this->attributes($attributes + [
                'gfeature.outcome' => $resolution->errorCode === '' ? 'success' : 'error',
                'gfeature.reason' => $resolution->reason,
                'gfeature.error_code' => $resolution->errorCode,
                'feature_flag.result.reason' => $resolution->reason,
                'feature_flag.result.variant' => $resolution->variant ?? '',
                'error.type' => $resolution->errorCode,
            ]);
            $this->evaluations->add(1, $result);
            $this->evaluationDuration->record((hrtime(true) - $started) / 1_000_000, $result);
            $span->setAttributes($result);
            if ($resolution->errorCode !== '') {
                $span->setStatus(StatusCode::STATUS_ERROR, $resolution->errorMessage);
            }

            return $resolution;
        } finally {
            $scope->detach();
            $span->end();
        }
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
