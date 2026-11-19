<?php

declare(strict_types=1);

namespace GFeature;

final class RuntimeEvents
{
    /**
     * @param callable(string): void $stale
     * @param callable(int): void $ready
     * @param callable(list<string>, int): void $changed
     * @param callable(string): void $error
     */
    public function __construct(
        public readonly mixed $stale,
        public readonly mixed $ready,
        public readonly mixed $changed,
        public readonly mixed $error,
    ) {
    }
}
