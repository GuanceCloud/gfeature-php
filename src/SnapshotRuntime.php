<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

final class SnapshotRuntime
{
    public readonly Transport $transport;
    private readonly LoggerInterface $logger;
    private ?Snapshot $snapshot = null;
    private ?DateTimeImmutable $loadedAt = null;
    private ?DateTimeImmutable $lastRefreshAt = null;
    private SnapshotSource $source = SnapshotSource::NONE;
    private bool $stale = false;
    private bool $initialized = false;
    private bool $closed = false;
    private bool $stopping = false;
    private string $lastError = '';
    private ?DateTimeImmutable $lastErrorAt = null;
    private string $lastErrorOperation = '';
    private bool $sseConnected = false;
    private ?DateTimeImmutable $lastSseEventAt = null;
    /** @var array<string, string> */
    private array $trustedKeys;
    private float $nextRefreshMs = 0;
    private float $retryMs;

    public function __construct(
        public readonly Config $config,
        public readonly Telemetry $telemetry,
        private readonly RuntimeEvents $events,
    ) {
        $this->transport = new Transport($config, $telemetry);
        $this->logger = $config->logger ?? new NullLogger();
        $this->trustedKeys = $config->trustedSigningKeys;
        $this->retryMs = $config->retryInitialMs;
        if ($config->initialSnapshot !== null) {
            $snapshot = match (true) {
                $config->initialSnapshot instanceof Snapshot => $config->initialSnapshot,
                is_string($config->initialSnapshot) => Snapshot::fromJson($config->initialSnapshot),
                default => new Snapshot($config->initialSnapshot),
            };
            $this->verifyScope($snapshot);
            $snapshot->verify($this->trustedKeys, $config->requireSignedSnapshots);
            $this->snapshot = $snapshot;
            $this->loadedAt = self::now();
            $this->source = SnapshotSource::INITIAL;
        }
    }

    public function initialize(): bool
    {
        if ($this->closed) {
            throw new RuntimeException('provider is shut down');
        }
        if ($this->initialized) {
            return $this->stale;
        }
        $this->stopping = false;
        if ($this->config->mode === Mode::REMOTE_OFREP) {
            $this->initialized = true;
            $this->lastRefreshAt = self::now();
            return false;
        }
        if ($this->snapshot !== null) {
            $this->guardSnapshot($this->snapshot);
        }
        $this->loadCache();
        if ($this->config->endpoint !== '') {
            try {
                $this->refresh(false);
            } catch (\Throwable $error) {
                if ($this->snapshot === null) {
                    throw new RuntimeException('initial snapshot refresh failed: ' . $error->getMessage(), previous: $error);
                }
            }
        }
        if ($this->snapshot === null) {
            throw new RuntimeException('no valid snapshot is available');
        }
        $this->lastRefreshAt ??= $this->loadedAt ?? self::now();
        if ($this->config->endpoint === '' && $this->source === SnapshotSource::CACHE) {
            $this->failure('refresh', 'using cached snapshot without an endpoint');
            $this->stale = true;
        }
        $this->initialized = true;
        if ($this->nextRefreshMs === 0.0) {
            $this->nextRefreshMs = self::monotonicMilliseconds() + $this->config->refreshIntervalMs;
        }

        return $this->stale;
    }

    public function shutdown(): void
    {
        $this->closed = true;
        $this->stopping = true;
        $this->initialized = false;
        $this->sseConnected = false;
        $this->stopping = false;
    }

    public function refresh(bool $emitEvents = true): void
    {
        if ($this->closed) {
            throw new RuntimeException('provider is shut down');
        }
        if ($this->config->endpoint === '') {
            throw new RuntimeException('refresh requires an endpoint');
        }
        try {
            $this->telemetry->operation('gfeature.snapshot.refresh', fn () => $this->fetchSnapshot($emitEvents));
            $this->retryMs = $this->config->retryInitialMs;
            $this->nextRefreshMs = self::monotonicMilliseconds() + $this->config->refreshIntervalMs;
        } catch (\Throwable $error) {
            $this->markRefreshFailure($error, $emitEvents);
            $this->nextRefreshMs = self::monotonicMilliseconds() + $this->jitter($this->retryMs);
            $this->retryMs = min($this->retryMs * 2, $this->config->retryMaxMs);
            throw $error;
        }
    }

    public function readyForEvaluation(): bool
    {
        return $this->initialized && !$this->closed;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** @param array<string, mixed> $context */
    public function evaluate(string $flagKey, mixed $defaultValue, array $context): Resolution
    {
        if (!$this->readyForEvaluation()) {
            return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'provider is not initialized');
        }
        $this->refreshIfDue();
        if ($this->snapshot === null) {
            return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'provider has no usable snapshot');
        }
        if ($this->stale && $this->lastRefreshAt !== null) {
            $staleAge = self::wallMilliseconds() - ((float) $this->lastRefreshAt->format('U.u') * 1_000);
            if ($staleAge < 0 || $staleAge > $this->config->maxStaleMs) {
                return Resolution::error($defaultValue, 'GENERAL', 'snapshot exceeded max stale duration');
            }
        }
        $resolution = $this->snapshot->evaluate($flagKey, $defaultValue, $context);
        if ($this->stale && $resolution->errorCode === '') {
            $resolution->reason = 'STALE';
        }
        if ($this->loadedAt !== null) {
            $resolution->metadata['gfeature.snapshot_age_ms'] = max(0, (int) (self::wallMilliseconds() - ((float) $this->loadedAt->format('U.u') * 1_000)));
        }

        return $resolution;
    }

    public function currentSnapshot(): ?Snapshot
    {
        return $this->snapshot;
    }

    public function diagnostics(): Diagnostics
    {
        $state = match (true) {
            $this->stopping => ProviderState::STOPPING,
            $this->initialized && $this->stale => ProviderState::STALE,
            $this->initialized => ProviderState::READY,
            default => ProviderState::NOT_READY,
        };

        return new Diagnostics(
            state: $state,
            mode: $this->config->mode,
            project: $this->config->project,
            environment: $this->config->environment,
            revision: $this->snapshot?->revision() ?? 0,
            etag: $this->snapshot?->etag() ?? '',
            snapshotSource: $this->source,
            loadedAt: $this->loadedAt,
            lastRefreshAt: $this->lastRefreshAt,
            lastError: $this->lastError,
            lastErrorAt: $this->lastErrorAt,
            lastErrorOperation: $this->lastErrorOperation,
            sseConnected: $this->sseConnected,
            lastSseEventAt: $this->lastSseEventAt,
        );
    }

    /** @param array<string, string> $keys */
    public function updateTrustedSigningKeys(array $keys): void
    {
        if ($this->closed) {
            throw new RuntimeException('provider is shut down');
        }
        foreach ($keys as $id => $key) {
            if ($id === '' || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new \InvalidArgumentException("trusted signing key {$id} is invalid");
            }
        }
        $this->snapshot?->verify($keys, $this->config->requireSignedSnapshots);
        $this->trustedKeys = $keys;
    }

    /**
     * Run the blocking SSE reconnect loop for a long-running CLI/server worker.
     * @param callable(): bool|null $shouldStop
     */
    public function runSseWorker(mixed $shouldStop = null, ?int $maxConnections = null): void
    {
        if ($this->closed) {
            throw new RuntimeException('provider is shut down');
        }
        if ($this->config->disableSse || $this->config->endpoint === '') {
            throw new RuntimeException('SSE worker is disabled or has no endpoint');
        }
        if ($shouldStop !== null && !is_callable($shouldStop)) {
            throw new \InvalidArgumentException('SSE stop callback must be callable');
        }
        if ($maxConnections !== null && $maxConnections < 1) {
            throw new \InvalidArgumentException('SSE max connections must be positive');
        }
        $connections = 0;
        $retry = $this->config->retryInitialMs;
        while (($shouldStop === null || !$shouldStop()) && ($maxConnections === null || $connections < $maxConnections)) {
            ++$connections;
            try {
                $this->telemetry->operation('gfeature.sse.connect', fn () => SseConsumer::consume($this, $shouldStop));
                $retry = $this->config->retryInitialMs;
            } catch (\Throwable $error) {
                if ($shouldStop === null || !$shouldStop()) {
                    $this->recordError('sse', $error);
                }
            }
            if ($shouldStop !== null && $shouldStop()) {
                return;
            }
            if ($maxConnections !== null && $connections >= $maxConnections) {
                return;
            }
            usleep((int) ($this->jitter($retry) * 1_000));
            $retry = min($retry * 2, $this->config->retryMaxMs);
        }
    }

    /** @param callable(): bool|null $shouldStop */
    public function consumeSseOnce(mixed $shouldStop = null): void
    {
        if ($this->closed) {
            throw new RuntimeException('provider is shut down');
        }
        if ($shouldStop !== null && !is_callable($shouldStop)) {
            throw new \InvalidArgumentException('SSE stop callback must be callable');
        }
        SseConsumer::consume($this, $shouldStop);
    }

    public function eventsUrl(): string
    {
        return $this->config->clientToken !== '' ? $this->config->runtimeUrl('/events') : rtrim($this->config->endpoint, '/') . '/api/v1/runtime/projects/' . rawurlencode($this->config->project) . '/environments/' . rawurlencode($this->config->environment) . '/events';
    }

    public function setSseConnected(bool $connected): void
    {
        $this->sseConnected = $connected;
        if ($connected) {
            $this->clearError('sse');
        }
    }

    public function recordSseEvent(string $type): void
    {
        $this->lastSseEventAt = self::now();
        $this->telemetry->recordSseEvent($type);
    }

    public function recordError(string $operation, \Throwable $error): void
    {
        $this->failure($operation, $error->getMessage());
        $this->logger->warning('gfeature operation failed', ['operation' => $operation, 'exception' => $error]);
    }

    public function clearError(string $operation): void
    {
        if ($this->lastErrorOperation === $operation) {
            $this->lastError = '';
            $this->lastErrorAt = null;
            $this->lastErrorOperation = '';
        }
    }

    public function warning(string $message): void
    {
        $this->logger->warning($message);
    }

    private function refreshIfDue(): void
    {
        if (!$this->initialized || $this->config->mode !== Mode::LOCAL_SNAPSHOT || $this->config->endpoint === '' || self::monotonicMilliseconds() < $this->nextRefreshMs) {
            return;
        }
        try {
            $this->refresh();
        } catch (\Throwable) {
            // Evaluation continues with the last valid snapshot until max-stale.
        }
    }

    private function loadCache(): void
    {
        try {
            $cached = CacheStore::load($this->config, $this->trustedKeys);
        } catch (\Throwable $error) {
            $this->logger->warning('gfeature cache load failed', ['exception' => $error]);
            return;
        }
        if ($cached === null || ($this->snapshot !== null && $this->snapshot->revision() >= $cached[0]->revision())) {
            return;
        }
        $this->guardSnapshot($cached[0]);
        [$this->snapshot, $this->loadedAt] = $cached;
        $this->source = SnapshotSource::CACHE;
    }

    private function fetchSnapshot(bool $emitEvents): void
    {
        $current = $this->snapshot;
        $headers = $current !== null && $current->etag() !== '' ? ['If-None-Match' => $current->etag()] : [];
        $url = $this->config->clientToken !== '' ? $this->config->runtimeUrl('/snapshot') : rtrim($this->config->endpoint, '/') . '/api/v1/runtime/projects/' . rawurlencode($this->config->project) . '/environments/' . rawurlencode($this->config->environment) . '/snapshot';
        $response = $this->transport->request('GET', $url, extraHeaders: $headers);
        if ($response->status === 304) {
            if ($current === null) {
                throw new RuntimeException('snapshot endpoint returned 304 without a current snapshot');
            }
            $this->markRefreshSuccess($current->revision(), SnapshotSource::ENDPOINT, $emitEvents);
            return;
        }
        if ($response->status !== 200) {
            throw new RuntimeException("snapshot endpoint returned HTTP {$response->status}");
        }
        $candidate = Snapshot::fromJson($response->body);
        $candidate->verify($this->trustedKeys, $this->config->requireSignedSnapshots);
        $this->verifyScope($candidate);
        if ($current !== null && $candidate->revision() < $current->revision()) {
            throw new RuntimeException("snapshot revision regressed from {$current->revision()} to {$candidate->revision()}");
        }
        if ($current !== null && $candidate->revision() === $current->revision() && !Revision::same($current, $candidate)) {
            throw new RuntimeException("snapshot revision {$candidate->revision()} changed immutable content");
        }
        $this->guardSnapshot($candidate);
        $wasStale = $this->stale;
        $this->snapshot = $candidate;
        $this->loadedAt = self::now();
        $this->lastRefreshAt = self::now();
        $this->stale = false;
        $this->source = SnapshotSource::ENDPOINT;
        $this->clearError('refresh');
        if ($emitEvents && $wasStale) {
            ($this->events->ready)($candidate->revision());
        }
        if ($emitEvents && $current !== null && $current->revision() !== $candidate->revision()) {
            ($this->events->changed)(Revision::changedFlags($current, $candidate), $candidate->revision());
        }
        try {
            CacheStore::save($this->config, $candidate, $this->trustedKeys);
        } catch (\Throwable $error) {
            $this->logger->warning('gfeature cache write failed', ['exception' => $error]);
        }
    }

    private function markRefreshSuccess(int $revision, SnapshotSource $source, bool $emitEvents): void
    {
        $wasStale = $this->stale;
        $this->lastRefreshAt = self::now();
        $this->stale = false;
        $this->source = $source;
        $this->clearError('refresh');
        if ($emitEvents && $wasStale) {
            ($this->events->ready)($revision);
        }
    }

    private function guardSnapshot(Snapshot $snapshot): void
    {
        $guard = $this->config->snapshotRevisionGuard;
        if ($guard === null) {
            return;
        }
        try {
            $guard->checkAndAdvance(SnapshotCheckpoint::fromSnapshot($snapshot));
        } catch (\Throwable $error) {
            throw new RuntimeException(
                'snapshot revision guard rejected checkpoint: ' . $error->getMessage(),
                previous: $error,
            );
        }
    }

    private function markRefreshFailure(\Throwable $error, bool $emitEvents): void
    {
        $hadSnapshot = $this->snapshot !== null;
        $wasStale = $this->stale;
        $this->stale = $hadSnapshot;
        $this->failure('refresh', $error->getMessage());
        $this->logger->warning('gfeature snapshot refresh failed', ['exception' => $error]);
        if ($emitEvents && $hadSnapshot && !$wasStale) {
            ($this->events->stale)($error->getMessage());
        } elseif ($emitEvents && !$hadSnapshot) {
            ($this->events->error)($error->getMessage());
        }
    }

    private function failure(string $operation, string $message): void
    {
        $this->lastError = $message;
        $this->lastErrorAt = self::now();
        $this->lastErrorOperation = $operation;
    }

    private function verifyScope(Snapshot $snapshot): void
    {
        if ($snapshot->project() !== $this->config->project || $snapshot->environment() !== $this->config->environment) {
            throw new \InvalidArgumentException("snapshot scope is {$snapshot->project()}/{$snapshot->environment()}, want {$this->config->project}/{$this->config->environment}");
        }
    }

    private function jitter(float $duration): float
    {
        if ($this->config->jitterRatio === 0.0) {
            return $duration;
        }
        $factor = 1 + ((random_int(0, PHP_INT_MAX) / PHP_INT_MAX) * 2 - 1) * $this->config->jitterRatio;

        return max(0, $duration * $factor);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function wallMilliseconds(): float
    {
        return microtime(true) * 1_000;
    }

    private static function monotonicMilliseconds(): float
    {
        return hrtime(true) / 1_000_000;
    }
}
