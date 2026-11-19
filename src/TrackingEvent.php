<?php

declare(strict_types=1);

namespace GFeature;

final class TrackingEvent
{
    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $targetingKey,
        public readonly array $context,
        public readonly float $value,
        public readonly array $attributes,
    ) {
    }
}
