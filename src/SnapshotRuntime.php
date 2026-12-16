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
    private int $emptyRevision = 0;
    private bool $empty = false;
    private string $cacheEpoch = '';
    private int $generation = 0;
    private ?DateTimeImmutable $loadedAt = null;
    private ?DateTimeImmutable $lastRefreshAt = null;
    private SnapshotSource $source = SnapshotSource::NONE;
    private bool $stale = false;
    // An Error without a snapshot also needs Ready on recovery, even if SSE replaces lastError.
    private bool $refreshError = false;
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
        $this->syncInvalidation();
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
        if ($this->snapshot === null && !$this->empty) {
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
    public function evaluate(string $flagKey, mixed $defaultValue, array $context, ?Resolution $failure = null): Resolution
    {
        if (!$this->readyForEvaluation()) {
            return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'provider is not initialized');
        }
        try {
            $this->syncInvalidation();
        } catch (\Throwable) {
            return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'snapshot cache invalidation is unavailable');
        }
        if ($failure === null) {
            $this->refreshIfDue();
        }
        if ($this->empty) {
            return Resolution::error($defaultValue, 'FLAG_NOT_FOUND', 'snapshot view is empty');
        }
        if ($this->snapshot === null) {
            return Resolution::error($defaultValue, 'PROVIDER_NOT_READY', 'provider has no usable snapshot');
        }
        if ($this->stale && $this->lastRefreshAt !== null) {
            $staleAge = self::wallMilliseconds() - ((float) $this->lastRefreshAt->format('U.u') * 1_000);
            if ($staleAge < 0 || $staleAge > $this->config->maxStaleMs) {
                return Resolution::error($defaultValue, 'GENERAL', 'snapshot exceeded max stale duration');
            }
        }
        $resolution = $failure ?? $this->snapshot->evaluate($flagKey, $defaultValue, $context)->checked($defaultValue);
        if ($resolution->errorCode !== '') {
            $this->snapshot->annotateFallback($flagKey, $resolution);
        }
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
            $this->initialized && !$this->refreshError => ProviderState::READY,
            default => ProviderState::NOT_READY,
        };

        return new Diagnostics(
            state: $state,
            mode: $this->config->mode,
            project: $this->config->project,
            environment: $this->config->environment,
            revision: $this->snapshot?->revision() ?? ($this->empty ? $this->emptyRevision : 0),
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
        if ($this->closed) throw new RuntimeException('provider is shut down');
        throw new \LogicException('snapshot signing is disabled');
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
        while (!$this->sseShouldStop($shouldStop) && ($maxConnections === null || $connections < $maxConnections)) {
            ++$connections;
            try {
                $this->telemetry->operation('gfeature.sse.connect', fn () => SseConsumer::consume($this, fn (): bool => $this->sseShouldStop($shouldStop)));
                $retry = $this->config->retryInitialMs;
            } catch (\Throwable $error) {
                if (!$this->sseShouldStop($shouldStop)) {
                    $this->recordError('sse', $error);
                }
            }
            if ($this->sseShouldStop($shouldStop)) {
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
    private function sseShouldStop(mixed $shouldStop): bool
    {
        return $this->closed || ($shouldStop !== null && $shouldStop());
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

    public function authorizationGeneration(): int
    {
        $this->syncInvalidation();
        return $this->generation;
    }

    public function invalidateSseAuthorization(RuntimeException $error, int $generation): void
    {
        if ($this->closed || $this->authorizationGeneration() !== $generation) return;
        $this->clearSnapshot();
        $this->cacheEpoch = CacheStore::invalidate($this->config);
        $this->markRefreshFailure($error, true);
    }

    private function syncInvalidation(): void
    {
        $state = CacheStore::invalidation($this->config);
        if ($this->cacheEpoch !== $state['epoch']) {
            $this->clearSnapshot();
            $this->cacheEpoch = $state['epoch'];
        }
        $this->emptyRevision = max($this->emptyRevision, $state['emptyRevision']);
    }

    private function clearSnapshot(): void
    {
        ++$this->generation;
        $this->snapshot = null;
        $this->empty = false;
        $this->loadedAt = null;
        $this->source = SnapshotSource::NONE;
    }

    private static function tagForWeakComparison(string $tag): string
    {
        return preg_match('/\AW\/"[!\x23-\x7e\x80-\xff]*"\z/', $tag) === 1 ? substr($tag, 2) : $tag;
    }

    private function fetchSnapshot(bool $emitEvents): void
    {
        $this->syncInvalidation();
        $epoch = $this->cacheEpoch;
        $generation = $this->generation;
        $current = $this->snapshot;
        $headers = $current !== null && $current->etag() !== '' ? ['If-None-Match' => $current->etag()] : [];
        $url = $this->config->clientToken !== '' ? $this->config->runtimeUrl('/snapshot') : rtrim($this->config->endpoint, '/') . '/api/v1/runtime/projects/' . rawurlencode($this->config->project) . '/environments/' . rawurlencode($this->config->environment) . '/snapshot';
        $response = $this->transport->request('GET', $url, extraHeaders: $headers, snapshotResponse: true);
        $this->syncInvalidation();
        if ($generation !== $this->generation) {
            throw new RuntimeException('snapshot response was superseded by invalidation');
        }
        $responseEtag = array_change_key_case($response->headers)['etag'] ?? null;
        if ($response->status === 304) {
            if ($current === null || $current->etag() === '') {
                throw new RuntimeException('snapshot endpoint returned 304 without a current snapshot ETag');
            }
            if ($responseEtag !== null && self::tagForWeakComparison($responseEtag) !== self::tagForWeakComparison($current->etag())) {
                throw new RuntimeException('304 response ETag does not match the conditional request');
            }
            $this->markRefreshSuccess($current->revision(), SnapshotSource::ENDPOINT, $emitEvents);
            return;
        }
        if ($response->status !== 200) {
            $revision = $response->status === 404 ? self::emptyViewRevision($response) : null;
            if ($revision !== null) {
                if ($revision < $this->emptyRevision || ($current !== null && $revision <= $current->revision())) {
                    throw new RuntimeException('VIEW_EMPTY revision is older than or conflicts with an applied revision');
                }
                $changed = !$this->empty || $revision !== $this->emptyRevision;
                $this->emptyRevision = $revision;
                if ($changed) {
                    $this->clearSnapshot();
                    $this->cacheEpoch = CacheStore::invalidate($this->config, $revision);
                }
                $this->empty = true;
                $this->markRefreshSuccess($revision, SnapshotSource::ENDPOINT, $emitEvents);
                if ($emitEvents && $current !== null) {
                    $removed = array_map('strval', array_keys($current->data()['flags']));
                    sort($removed, SORT_STRING);
                    ($this->events->changed)($removed, $revision);
                }
                return;
            }
            if ($response->status < 500 && !in_array($response->status, [408, 429], true)) {
                $this->clearSnapshot();
                $this->cacheEpoch = CacheStore::invalidate($this->config);
            }
            throw new RuntimeException("snapshot endpoint returned HTTP {$response->status}");
        }
        $candidate = Snapshot::fromJson($response->body);
        $candidate->verifyDeliveredIntegrity($this->trustedKeys, $this->config->requireSignedSnapshots);
        $this->verifyScope($candidate);
        if ($responseEtag !== null && self::tagForWeakComparison($responseEtag) !== self::tagForWeakComparison($candidate->etag())) {
            throw new RuntimeException('snapshot response ETag does not match the snapshot document');
        }
        if ($candidate->revision() <= $this->emptyRevision) {
            throw new RuntimeException('snapshot revision is at or below the empty-view revision');
        }
        if ($current !== null && $candidate->revision() < $current->revision()) {
            throw new RuntimeException("snapshot revision regressed from {$current->revision()} to {$candidate->revision()}");
        }
        if ($current !== null && $candidate->revision() === $current->revision() && !Revision::same($current, $candidate)) {
            throw new RuntimeException("snapshot revision {$candidate->revision()} changed immutable content");
        }
        $this->guardSnapshot($candidate);
        $this->syncInvalidation();
        if ($generation !== $this->generation) {
            throw new RuntimeException('snapshot response was superseded by invalidation');
        }
        $wasEmpty = $this->empty;
        $this->empty = false;
        $this->snapshot = $candidate;
        $this->loadedAt = self::now();
        $this->markRefreshSuccess($candidate->revision(), SnapshotSource::ENDPOINT, $emitEvents, $wasEmpty);
        if ($emitEvents && $wasEmpty) {
            $added = array_map('strval', array_keys($candidate->data()['flags']));
            sort($added, SORT_STRING);
            ($this->events->changed)($added, $candidate->revision());
        } elseif ($emitEvents && $current !== null && $current->revision() !== $candidate->revision()) {
            ($this->events->changed)(Revision::changedFlags($current, $candidate), $candidate->revision());
        }
        try {
            CacheStore::save($this->config, $candidate, $this->trustedKeys, $epoch);
        } catch (\Throwable $error) {
            $this->logger->warning('gfeature cache write failed', ['exception' => $error]);
        }
    }

    private static function emptyViewRevision(HttpResponse $response): ?int
    {
        if (strlen($response->body) > 4096) return null;
        try {
            $error = Transport::parseObject($response);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $metadata = $error['metadata'] ?? null;
        $revision = is_array($metadata) ? ($metadata['revision'] ?? null) : null;
        return ($error['errorCode'] ?? '') === 'VIEW_EMPTY' && is_int($revision)
            && $revision > 0 && $revision <= 9007199254740991 ? $revision : null;
    }

    private function markRefreshSuccess(int $revision, SnapshotSource $source, bool $emitEvents, bool $wasEmpty = false): void
    {
        ++$this->generation;
        $notify = $this->stale || $this->refreshError || $wasEmpty;
        $this->refreshError = false;
        $this->lastRefreshAt = self::now();
        $this->stale = false;
        $this->source = $source;
        $this->clearError('refresh');
        if ($emitEvents && $notify) {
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
            $this->refreshError = true;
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
        if (!$this->config->matchesScope($snapshot)) {
            throw new \InvalidArgumentException("snapshot scope mismatch (project {$snapshot->project()}, environment {$snapshot->environment()})");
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
