<?php

declare(strict_types=1);

namespace GFeature;

/** @internal */
final class DataKitInstrument
{
    public function __construct(private readonly DataKitMetrics $meter, private readonly string $name) {}

    /** @param array<string,scalar> $attributes */
    public function add(float $value, array $attributes): void
    {
        $this->meter->observe($this->name, $value, $attributes, false);
    }

    /** @param array<string,scalar> $attributes */
    public function record(float $value, array $attributes): void
    {
        $this->meter->observe($this->name, $value, $attributes, true);
    }
}
