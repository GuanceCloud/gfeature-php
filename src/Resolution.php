<?php

declare(strict_types=1);

namespace GFeature;

final class Resolution
{
    /** @param array<string, bool|float|int|string> $metadata */
    public function __construct(
        public mixed $value,
        public ?string $variant = null,
        public string $reason = '',
        public string $errorCode = '',
        public string $errorMessage = '',
        public array $metadata = [],
    ) {
    }

    public static function error(mixed $defaultValue, string $code, string $message): self
    {
        return new self($defaultValue, reason: 'ERROR', errorCode: $code, errorMessage: $message);
    }
}
