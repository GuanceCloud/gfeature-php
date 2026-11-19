<?php

declare(strict_types=1);

namespace GFeature;

/**
 * Application-owned durable high-water mark.
 *
 * Implementations must atomically accept higher checkpoints, idempotently
 * accept identical checkpoints, and reject revision replay or content conflict.
 * The callback must return within an application-defined bounded deadline.
 */
interface SnapshotRevisionGuard
{
    public function checkAndAdvance(SnapshotCheckpoint $checkpoint): void;
}
