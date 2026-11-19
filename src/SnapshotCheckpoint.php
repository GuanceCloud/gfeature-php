<?php

declare(strict_types=1);

namespace GFeature;

final class SnapshotCheckpoint
{
    public function __construct(
        public readonly string $project,
        public readonly string $environment,
        public readonly int $revision,
        public readonly string $fingerprint,
    ) {
    }

    public static function fromSnapshot(Snapshot $snapshot): self
    {
        return new self(
            project: $snapshot->project(),
            environment: $snapshot->environment(),
            revision: $snapshot->revision(),
            fingerprint: hash('sha256', $snapshot->canonicalPayload()),
        );
    }
}
