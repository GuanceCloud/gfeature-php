<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;
use RuntimeException;

final class Jcs
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    public static function encode(mixed $value): string
    {
        return self::withRoundTripPrecision(static fn (): string => self::value($value));
    }

    /** Serialize the wire document without changing object member order or numeric types. */
    public static function wireJson(mixed $value): string
    {
        return self::withRoundTripPrecision(static fn (): string => json_encode($value, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @param callable():string $encode */
    private static function withRoundTripPrecision(callable $encode): string
    {
        // PHP's shortest round-tripping binary64 representation depends on this ini option.
        $precision = ini_get('serialize_precision');
        if ($precision === '-1') {
            return $encode();
        }
        if ($precision === false || ini_set('serialize_precision', '-1') === false) {
            throw new RuntimeException('cannot enable round-trip JSON number encoding');
        }
        try {
            return $encode();
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    private static function value(mixed $value): string
    {
        if (is_float($value)) {
            if ($value == 0.0) {
                return '0';
            }
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
            if (!str_contains($encoded, 'e')) {
                return $encoded;
            }
            [$mantissa, $exponent] = explode('e', $encoded);
            $mantissa = str_ends_with($mantissa, '.0') ? substr($mantissa, 0, -2) : $mantissa;
            $power = (int) $exponent;
            if ($power < -6 || $power >= 21) {
                return $mantissa . 'e' . ($power >= 0 ? '+' : '') . $power;
            }
            $digits = str_replace(['-', '.'], '', $mantissa);
            $point = $power + 1;
            $sign = $value < 0 ? '-' : '';
            if ($point <= 0) {
                return $sign . '0.' . str_repeat('0', -$point) . $digits;
            }
            return $sign . ($point >= strlen($digits)
                ? str_pad($digits, $point, '0')
                : substr($digits, 0, $point) . '.' . substr($digits, $point));
        }
        if (is_array($value) && array_is_list($value)) {
            return '[' . implode(',', array_map(self::value(...), $value)) . ']';
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $fields = (array) $value;
            uksort($fields, static fn (int|string $a, int|string $b): int => strcmp(
                mb_convert_encoding((string) $a, 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding((string) $b, 'UTF-16BE', 'UTF-8')
            ));
            $members = [];
            foreach ($fields as $key => $entry) {
                $members[] = json_encode((string) $key, self::JSON_FLAGS) . ':' . self::value($entry);
            }
            return '{' . implode(',', $members) . '}';
        }
        if (is_object($value)) {
            throw new InvalidArgumentException('unsupported JSON object');
        }
        return json_encode($value, self::JSON_FLAGS);
    }
}
