<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OpenFeature\implementation\provider\AbstractProvider;
use OpenFeature\implementation\provider\ResolutionDetailsBuilder;
use OpenFeature\implementation\provider\ResolutionError;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\ResolutionDetails;
use Psr\Log\NullLogger;
use Throwable;

final class GFeatureProvider extends AbstractProvider
{
    protected static string $NAME = 'gfeature';
    private const METRICS_UNAVAILABLE = 'configure OpenTelemetry Metrics by passing TelemetryConfig(meterProvider: ...), configure the DataWay OTLP endpoint and headers, or select the DataKit metrics writer';
    private readonly Telemetry $telemetry;
    private readonly SnapshotRuntime $runtime;
    private readonly OfrepClient $ofrep;
    /** @var array<string, list<callable(array<string, mixed>): void>> */
    private array $listeners = [];

    public function __construct(private readonly Config $config)
    {
        $this->setLogger($config->logger ?? new NullLogger());
        $this->telemetry = new Telemetry($config);
        $this->setHooks($this->telemetry->enabled ? [new TelemetryHook($this->telemetry)] : []);
        $this->runtime = new SnapshotRuntime($config, $this->telemetry, new RuntimeEvents(
            stale: fn (string $message) => $this->emit(ProviderEvent::STALE, ['message' => $message]),
            ready: fn (int $revision) => $this->emit(ProviderEvent::READY, ['revision' => $revision]),
            changed: fn (array $flags, int $revision) => $this->emit(ProviderEvent::CONFIGURATION_CHANGED, ['flagsChanged' => $flags, 'revision' => $revision]),
            error: fn (string $message) => $this->emit(ProviderEvent::ERROR, ['message' => $message]),
        ));
        $this->ofrep = new OfrepClient($config, $this->runtime->transport, $this->telemetry);
        $this->initialize();
    }

    public function initialize(): void
    {
        try {
            if (!$this->telemetry->metricsConfigured) {
                throw new \RuntimeException(self::METRICS_UNAVAILABLE);
            }
            if ($this->config->mode === Mode::REMOTE_OFREP && !$this->config->disableRemoteHealthCheck) {
                $this->checkHealth();
            }
            $this->runtime->initialize();
            $this->runtime->clearError('init');
        } catch (Throwable $error) {
            $this->runtime->recordError('init', $error);
            throw $error;
        }
    }

    public function shutdown(): void
    {
        $this->runtime->shutdown();
        $this->flushMetrics();
    }

    /** Flush dedicated metrics from a long-running worker's one-second timer. */
    public function flushMetrics(): void
    {
        $this->telemetry->flushMetrics();
    }

    public function resolveBooleanValue(string $flagKey, bool $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->details($this->resolveWithMetadata($flagKey, $defaultValue, $context));
    }

    public function resolveStringValue(string $flagKey, string $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->details($this->resolveWithMetadata($flagKey, $defaultValue, $context));
    }

    public function resolveIntegerValue(string $flagKey, int $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->details($this->resolveWithMetadata($flagKey, $defaultValue, $context));
    }

    public function resolveFloatValue(string $flagKey, float $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->details($this->resolveWithMetadata($flagKey, $defaultValue, $context));
    }

    public function resolveObjectValue(string $flagKey, array $defaultValue, ?EvaluationContext $context = null): ResolutionDetails
    {
        return $this->details($this->resolveWithMetadata($flagKey, $defaultValue, $context));
    }

    public function refresh(): void
    {
        if ($this->config->mode !== Mode::LOCAL_SNAPSHOT) {
            throw new \RuntimeException('refresh is only available in local snapshot mode');
        }
        $this->runtime->refresh();
    }

    public function checkHealth(): void
    {
        if ($this->runtime->isClosed()) {
            throw new \RuntimeException('provider is shut down');
        }
        if ($this->config->endpoint === '') {
            throw new \RuntimeException('health check requires an endpoint');
        }
        try {
            $this->ofrep->checkHealth();
            $this->runtime->clearError('health');
        } catch (Throwable $error) {
            $this->runtime->recordError('health', $error);
            throw $error;
        }
    }

    public function diagnostics(): Diagnostics
    {
        return $this->runtime->diagnostics();
    }

    /** @param array<string, string> $keys */
    public function updateTrustedSigningKeys(array $keys): void
    {
        $this->runtime->updateTrustedSigningKeys($keys);
    }

    /** @param callable(): bool|null $shouldStop */
    public function runSseWorker(mixed $shouldStop = null, ?int $maxConnections = null): void
    {
        $this->runtime->runSseWorker($shouldStop, $maxConnections);
    }

    /** @param callable(): bool|null $shouldStop */
    public function consumeSseOnce(mixed $shouldStop = null): void
    {
        $this->runtime->consumeSseOnce($shouldStop);
    }

    /** @param callable(array<string, mixed>): void $listener */
    public function addEventListener(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /** @param array<string, mixed> $attributes */
    public function track(string $name, ?EvaluationContext $context = null, float $value = 0, array $attributes = []): void
    {
        if (!$this->runtime->readyForEvaluation()) {
            $error = new \RuntimeException('provider is not initialized');
            $this->runtime->recordError('track', $error);
            $this->telemetry->recordTracking($name, $error);

            return;
        }
        try {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('tracking value must be finite');
            }
            $normalized = self::context($context);
            $event = new TrackingEvent($name, is_string($normalized['targetingKey'] ?? null) ? $normalized['targetingKey'] : '', $normalized, $value, self::jsonMap($attributes));
            if ($this->config->trackingHandler !== null) {
                ($this->config->trackingHandler)($event);
            }
            $this->runtime->clearError('track');
            $this->telemetry->recordTracking($name);
        } catch (Throwable $error) {
            $this->runtime->recordError('track', $error);
            $this->telemetry->recordTracking($name, $error);
        }
    }

    /** @param bool|string|int|float|array<array-key, mixed> $defaultValue */
    public function resolveWithMetadata(string $flagKey, bool|string|int|float|array $defaultValue, ?EvaluationContext $context = null): Resolution
    {
        return $this->telemetry->evaluation($flagKey, function () use ($flagKey, $defaultValue, $context): Resolution {
            try {
                $normalized = self::context($context);
            } catch (Throwable $error) {
                return Resolution::error($defaultValue, 'INVALID_CONTEXT', $error->getMessage());
            }
            if (!$this->runtime->readyForEvaluation()) {
                return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'provider is not initialized');
            }
            $resolution = $this->config->mode === Mode::REMOTE_OFREP
                ? $this->ofrep->evaluate($flagKey, $defaultValue, $normalized)
                : $this->runtime->evaluate($flagKey, $defaultValue, $normalized);

            return self::checkedResolution($resolution, $defaultValue);
        });
    }

    private static function checkedResolution(Resolution $resolution, mixed $defaultValue): Resolution
    {
        if ($resolution->errorCode !== '') {
            return $resolution;
        }
        $value = $resolution->value;
        $mismatch = match (true) {
            is_bool($defaultValue) && !is_bool($value) => 'resolved value is not boolean',
            is_string($defaultValue) && !is_string($value) => 'resolved value is not string',
            is_array($defaultValue) && !is_array($value) => 'resolved value is not an object',
            is_float($defaultValue) && !self::runtimeNumber($value) => 'resolved value is not a number',
            is_int($defaultValue) && (!self::runtimeNumber($value) || floor((float) $value) !== (float) $value) => 'resolved value is not an integer',
            is_int($defaultValue) && is_float($value) && (float) (int) $value !== $value => 'resolved integer is out of range',
            default => null,
        };
        if ($mismatch !== null) {
            return Resolution::error($defaultValue, 'TYPE_MISMATCH', $mismatch);
        }
        if (is_float($defaultValue)) {
            $resolution->value = (float) $value;
        } elseif (is_int($defaultValue)) {
            $resolution->value = (int) $value;
        }

        return $resolution;
    }

    private function details(Resolution $resolution): ResolutionDetails
    {
        $builder = (new ResolutionDetailsBuilder())->withValue($resolution->value)->withReason($resolution->reason);
        if ($resolution->variant !== null) {
            $builder->withVariant($resolution->variant);
        }
        if ($resolution->errorCode !== '') {
            $builder->withError(new ResolutionError(self::errorCode($resolution->errorCode), $resolution->errorMessage));
        }

        return $builder->build();
    }

    /** @return array<string, mixed> */
    private static function context(?EvaluationContext $context): array
    {
        if ($context === null) {
            return [];
        }
        $remaining = SnapshotValidator::MAX_JSON_NODES;
        $attributes = self::jsonMapWithBudget($context->getAttributes()->toArray(), $remaining);
        if ($context->getTargetingKey() !== null) {
            $attributes['targetingKey'] = self::jsonValue($context->getTargetingKey(), 1, $remaining);
        }

        return $attributes;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private static function jsonMap(array $value): array
    {
        $remaining = SnapshotValidator::MAX_JSON_NODES;

        return self::jsonMapWithBudget($value, $remaining);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private static function jsonMapWithBudget(array $value, int &$remaining): array
    {
        self::consumeJsonNode($remaining);
        $normalized = [];
        foreach ($value as $key => $entry) {
            $normalized[(string) $key] = self::jsonValue($entry, 1, $remaining);
        }
        if (!SnapshotValidator::validJson($normalized)) {
            throw new \InvalidArgumentException('value contains non-interoperable JSON');
        }

        return $normalized;
    }

    private static function jsonValue(mixed $value, int $depth, int &$remaining): mixed
    {
        if ($depth > 128) {
            throw new \InvalidArgumentException('value nesting exceeds depth 128');
        }
        self::consumeJsonNode($remaining);
        if ($value instanceof DateTimeInterface) {
            $utc = DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
            $fraction = rtrim($utc->format('u'), '0');
            return $utc->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . 'Z';
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $result = [];
            foreach ((array) $value as $key => $entry) {
                $result[$key] = self::jsonValue($entry, $depth + 1, $remaining);
            }
            return $value instanceof \stdClass ? (object) $result : $result;
        }
        if ($value === null || is_bool($value) || SnapshotValidator::isString($value) || SnapshotValidator::isNumber($value)) {
            return $value;
        }
        throw new \InvalidArgumentException('value contains an unsupported JSON value');
    }

    private static function consumeJsonNode(int &$remaining): void
    {
        if ($remaining === 0) {
            throw new \InvalidArgumentException('value exceeds JSON node budget 100000');
        }
        --$remaining;
    }

    private static function runtimeNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function errorCode(string $value): ErrorCode
    {
        return match ($value) {
            'PROVIDER_NOT_READY' => ErrorCode::PROVIDER_NOT_READY(),
            'FLAG_NOT_FOUND' => ErrorCode::FLAG_NOT_FOUND(),
            'PARSE_ERROR' => ErrorCode::PARSE_ERROR(),
            'TYPE_MISMATCH' => ErrorCode::TYPE_MISMATCH(),
            'TARGETING_KEY_MISSING' => ErrorCode::TARGETING_KEY_MISSING(),
            'INVALID_CONTEXT' => ErrorCode::INVALID_CONTEXT(),
            default => ErrorCode::GENERAL(),
        };
    }

    /** @param array<string, mixed> $details */
    private function emit(string $event, array $details): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            try {
                $listener($details);
            } catch (Throwable $error) {
                $this->runtime->recordError('event', $error);
            }
        }
    }
}
