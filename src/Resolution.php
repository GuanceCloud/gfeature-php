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

    /** @internal */
    public function checked(mixed $defaultValue): self
    {
        if ($this->errorCode !== '') {
            return $this;
        }
        $value = $this->value;
        $mismatch = match (true) {
            is_bool($defaultValue) && !is_bool($value) => 'resolved value is not boolean',
            is_string($defaultValue) && !is_string($value) => 'resolved value is not string',
            is_array($defaultValue) && !is_array($value) => 'resolved value is not an object',
            is_float($defaultValue) && !self::runtimeNumber($value) => 'resolved value is not a number',
            is_int($defaultValue) && (!self::runtimeNumber($value) || floor((float) $value) !== (float) $value) => 'resolved value is not an integer',
            is_int($defaultValue) && is_float($value) && (float) (int) $value !== $value => 'resolved integer is out of range',
            default => null,
        };
        if ($mismatch !== null) {
            $failure = Resolution::error($defaultValue, 'TYPE_MISMATCH', $mismatch);
            $version = $this->metadata['gfeature.flag_version'] ?? null;
            if (is_string($version)) {
                $failure->metadata['gfeature.flag_version'] = $version;
            }
            return $failure;
        }
        if (is_float($defaultValue)) {
            $this->value = (float) $value;
        } elseif (is_int($defaultValue)) {
            $this->value = (int) $value;
        }

        return $this;
    }

    private static function runtimeNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }
}
