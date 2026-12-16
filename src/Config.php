<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final class Config
{
    public readonly string $cacheDir;

    /**
     * @param array<string, mixed>|string|Snapshot|null $initialSnapshot Use raw JSON or Snapshot to preserve checksummed JSON types.
     * @param array<string, string> $trustedSigningKeys Deprecated. Leave empty for checksum-only delivery.
     * @param bool $requireSignedSnapshots Deprecated. Only false is accepted.
     * @param callable(): string|null $tokenSource
     * @param callable(TrackingEvent): void|null $trackingHandler
     */
    public function __construct(
        public readonly string $project = '',
        public readonly string $environment = '',
        public readonly string $endpoint = '',
        public readonly string $apiKey = '',
        public readonly mixed $tokenSource = null,
        public readonly Mode $mode = Mode::LOCAL_SNAPSHOT,
        public readonly ?HttpTransport $httpTransport = null,
        public readonly float $refreshIntervalMs = 30_000,
        public readonly float $timeoutMs = 2_000,
        public readonly float $maxStaleMs = 21_600_000,
        public readonly int $maxPayloadBytes = 8 << 20,
        public readonly int $maxSseEventBytes = 1 << 20,
        public readonly float $retryInitialMs = 500,
        public readonly float $retryMaxMs = 30_000,
        public readonly float $jitterRatio = 0.2,
        string $cacheDir = '',
        public readonly array|string|Snapshot|null $initialSnapshot = null,
        public readonly bool $disableSse = false,
        public readonly bool $disableRemoteHealthCheck = false,
        public readonly array $trustedSigningKeys = [],
        public readonly bool $requireSignedSnapshots = false,
        public readonly mixed $trackingHandler = null,
        public readonly ?TelemetryConfig $telemetry = null,
        public readonly ?LoggerInterface $logger = null,
        public readonly ?SnapshotRevisionGuard $snapshotRevisionGuard = null,
        public readonly string $clientToken = '',
    ) {
        if ($clientToken !== '') {
            if ($endpoint === '' || $apiKey !== '' || $tokenSource !== null || strpbrk($clientToken, "\r\n") !== false) {
                throw new InvalidArgumentException('invalid or conflicting DataWay configuration');
            }
        }
        $cachePrefix = $clientToken !== '' ? 'dataway-' : 'direct-';
        $credential = $clientToken !== '' ? $clientToken : $apiKey;
        $this->cacheDir = $cacheDir !== '' && $endpoint !== ''
            ? $cacheDir . DIRECTORY_SEPARATOR . $cachePrefix . hash('sha256', rtrim($endpoint, '/') . "\0" . $credential)
            : $cacheDir;
        $this->validate();
    }

    /** @param array<string, string> $env */
    public static function fromEnvironment(array $env = []): self
    {
        $value = static fn (string $key, string $default = ''): string => $env[$key] ?? (getenv($key) !== false ? (string) getenv($key) : $default);

        return new self(
            project: $value('GFEATURE_PROJECT'),
            environment: $value('GFEATURE_ENVIRONMENT'),
            endpoint: $value('GFEATURE_ENDPOINT'),
            apiKey: $value('GFEATURE_API_KEY'),
            clientToken: $value('GFEATURE_CLIENT_TOKEN'),
            mode: Mode::from($value('GFEATURE_MODE', Mode::LOCAL_SNAPSHOT->value) ?: Mode::LOCAL_SNAPSHOT->value),
            refreshIntervalMs: self::duration($value('GFEATURE_REFRESH_INTERVAL'), 30_000),
            timeoutMs: self::duration($value('GFEATURE_TIMEOUT'), 2_000),
            maxStaleMs: self::duration($value('GFEATURE_MAX_STALE'), 21_600_000),
            retryInitialMs: self::duration($value('GFEATURE_RETRY_INITIAL'), 500),
            retryMaxMs: self::duration($value('GFEATURE_RETRY_MAX'), 30_000),
            jitterRatio: (float) $value('GFEATURE_JITTER_RATIO', '0.2'),
            cacheDir: $value('GFEATURE_CACHE_DIR'),
            maxPayloadBytes: (int) $value('GFEATURE_MAX_PAYLOAD_BYTES', (string) (8 << 20)),
            maxSseEventBytes: (int) $value('GFEATURE_MAX_SSE_EVENT_BYTES', (string) (1 << 20)),
            disableSse: self::boolean($value('GFEATURE_DISABLE_SSE')),
            disableRemoteHealthCheck: self::boolean($value('GFEATURE_DISABLE_REMOTE_HEALTH_CHECK')),
            requireSignedSnapshots: self::boolean($value('GFEATURE_REQUIRE_SIGNED_SNAPSHOTS')),
            telemetry: new TelemetryConfig(disabled: self::boolean($value('GFEATURE_DISABLE_TELEMETRY'))),
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        if ($vars['apiKey'] !== '') {
            $vars['apiKey'] = '[REDACTED]';
        }
        if ($vars['clientToken'] !== '') {
            $vars['clientToken'] = '[REDACTED]';
        }

        return $vars;
    }

    public function runtimeUrl(string $path): string
    {
        return rtrim($this->endpoint, '/') . ($this->clientToken !== '' ? '/v1/gfeature' : '') . $path;
    }

    /** @internal */
    public function matchesScope(Snapshot $snapshot): bool
    {
        return $snapshot->environment() === $this->environment
            && ($this->clientToken !== '' || $snapshot->project() === $this->project);
    }

    private function validate(): void
    {
        if ($this->requireSignedSnapshots || $this->trustedSigningKeys !== []) {
            throw new InvalidArgumentException('snapshot signing is disabled');
        }
        if ($this->environment === '') {
            throw new InvalidArgumentException('environment is required');
        }
        if ($this->project === '' && $this->clientToken === '') {
            throw new InvalidArgumentException('project is required without a Client Token');
        }
        if (
            $this->project === '.' || $this->project === '..' || strpbrk($this->project, "\r\n\0") !== false
            || $this->environment === '.' || $this->environment === '..' || strpbrk($this->environment, "\r\n\0") !== false
        ) {
            throw new InvalidArgumentException('project and environment must not be dot segments or contain control characters');
        }
        if (strpbrk($this->apiKey, "\r\n") !== false) {
            throw new InvalidArgumentException('apiKey contains a newline');
        }
        if (!is_finite($this->timeoutMs) || !is_finite($this->refreshIntervalMs) || !is_finite($this->maxStaleMs) || !is_finite($this->retryInitialMs) || $this->timeoutMs <= 0 || $this->refreshIntervalMs <= 0 || $this->maxStaleMs <= 0 || $this->retryInitialMs <= 0) {
            throw new InvalidArgumentException('timeout and refresh durations must be positive');
        }
        if (!is_finite($this->retryMaxMs) || $this->retryMaxMs < $this->retryInitialMs) {
            throw new InvalidArgumentException('retry max must be at least retry initial');
        }
        if (!is_finite($this->jitterRatio) || $this->jitterRatio < 0 || $this->jitterRatio > 1) {
            throw new InvalidArgumentException('jitter ratio must be between 0 and 1');
        }
        if ($this->maxPayloadBytes < 1024 || $this->maxPayloadBytes > 1 << 30) {
            throw new InvalidArgumentException('max payload bytes must be between 1 KiB and 1 GiB');
        }
        if ($this->maxSseEventBytes < 1024 || $this->maxSseEventBytes > 16 << 20) {
            throw new InvalidArgumentException('max SSE event bytes must be between 1 KiB and 16 MiB');
        }
        if ($this->mode === Mode::REMOTE_OFREP && $this->endpoint === '') {
            throw new InvalidArgumentException('remote OFREP mode requires endpoint');
        }
        if ($this->mode === Mode::REMOTE_OFREP && $this->snapshotRevisionGuard !== null) {
            throw new InvalidArgumentException('snapshot revision guard is only supported in local snapshot mode');
        }
        if ($this->mode === Mode::LOCAL_SNAPSHOT && $this->endpoint === '' && $this->initialSnapshot === null && $this->cacheDir === '') {
            throw new InvalidArgumentException('local snapshot mode requires endpoint, initial snapshot, or cache directory');
        }
        if ($this->endpoint !== '') {
            if (strpbrk($this->endpoint, "\r\n\0") !== false) {
                throw new InvalidArgumentException('endpoint must not contain control characters');
            }
            $parts = parse_url($this->endpoint);
            if (
                $parts === false
                || !isset($parts['scheme'], $parts['host'])
                || !in_array($parts['scheme'], ['http', 'https'], true)
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'])
                || isset($parts['fragment'])
            ) {
                throw new InvalidArgumentException('endpoint must be an absolute HTTP URL without credentials, query, or fragment');
            }
        }
        if ($this->tokenSource !== null && !is_callable($this->tokenSource)) {
            throw new InvalidArgumentException('token source must be callable');
        }
        if ($this->trackingHandler !== null && !is_callable($this->trackingHandler)) {
            throw new InvalidArgumentException('tracking handler must be callable');
        }
        if (is_array($this->initialSnapshot) && ($this->initialSnapshot['integrity']['signature'] ?? '') !== '') {
            throw new InvalidArgumentException('signed initial snapshot must be raw JSON or a Snapshot to preserve JSON object types');
        }
    }

    private static function duration(string $value, float $default): float
    {
        if ($value === '') {
            return $default;
        }
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)(ms|s|m|h)?$/D', $value, $matches) !== 1) {
            throw new InvalidArgumentException("invalid duration {$value}");
        }
        $factor = match ($matches[2] ?? 'ms') {
            'ms' => 1,
            's' => 1_000,
            'm' => 60_000,
            'h' => 3_600_000,
        };

        return (float) $matches[1] * $factor;
    }

    private static function boolean(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        return match (strtolower($value)) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new InvalidArgumentException("invalid boolean {$value}"),
        };
    }
}
