<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;

final class Diagnostics
{
    public function __construct(
        public readonly ProviderState $state,
        public readonly Mode $mode,
        public readonly string $project,
        public readonly string $environment,
        public readonly int $revision = 0,
        public readonly string $etag = '',
        public readonly SnapshotSource $snapshotSource = SnapshotSource::NONE,
        public readonly ?DateTimeImmutable $loadedAt = null,
        public readonly ?DateTimeImmutable $lastRefreshAt = null,
        public readonly string $lastError = '',
        public readonly ?DateTimeImmutable $lastErrorAt = null,
        public readonly string $lastErrorOperation = '',
        public readonly bool $sseConnected = false,
        public readonly ?DateTimeImmutable $lastSseEventAt = null,
    ) {
    }
}
