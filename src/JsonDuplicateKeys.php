<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;

final class JsonDuplicateKeys
{
    public static function reject(string $json): void
    {
        $index = 0;
        self::value($json, $index, 0);
    }

    private static function value(string $json, int &$index, int $depth): void
    {
        self::whitespace($json, $index);
        $character = $json[$index] ?? '';
        if ($character === '{') self::object($json, $index, $depth + 1);
        elseif ($character === '[') self::array($json, $index, $depth + 1);
        elseif ($character === '"') self::string($json, $index);
        else while ($index < strlen($json) && !str_contains(" \t\r\n,}]", $json[$index])) ++$index;
    }

    private static function object(string $json, int &$index, int $depth): void
    {
        if ($depth > 128) throw new InvalidArgumentException('JSON nesting exceeds depth 128');
        $length = strlen($json);
        ++$index;
        $keys = [];
        self::whitespace($json, $index);
        while ($index < $length && $json[$index] !== '}') {
            if ($json[$index] !== '"') throw new InvalidArgumentException('expected JSON object key');
            $raw = self::string($json, $index);
            $key = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (!is_string($key)) throw new InvalidArgumentException('JSON object key must be a string');
            if (isset($keys[$key])) throw new InvalidArgumentException("duplicate JSON object key {$key}");
            $keys[$key] = true;
            self::whitespace($json, $index);
            if ($index >= $length || $json[$index] !== ':') throw new InvalidArgumentException('expected colon after JSON object key');
            ++$index;
            self::value($json, $index, $depth);
            self::whitespace($json, $index);
            if ($index < $length && $json[$index] === ',') {
                ++$index;
                self::whitespace($json, $index);
                if ($index >= $length || $json[$index] === '}') throw new InvalidArgumentException('trailing comma in JSON object');
            } elseif ($index >= $length || $json[$index] !== '}') {
                throw new InvalidArgumentException('unterminated JSON object');
            }
        }
        if ($index >= $length || $json[$index] !== '}') throw new InvalidArgumentException('unterminated JSON object');
        ++$index;
    }

    private static function array(string $json, int &$index, int $depth): void
    {
        if ($depth > 128) throw new InvalidArgumentException('JSON nesting exceeds depth 128');
        $length = strlen($json);
        ++$index;
        self::whitespace($json, $index);
        while ($index < $length && $json[$index] !== ']') {
            self::value($json, $index, $depth);
            self::whitespace($json, $index);
            if ($index < $length && $json[$index] === ',') {
                ++$index;
                self::whitespace($json, $index);
                if ($index >= $length || $json[$index] === ']') throw new InvalidArgumentException('trailing comma in JSON array');
            } elseif ($index >= $length || $json[$index] !== ']') {
                throw new InvalidArgumentException('unterminated JSON array');
            }
        }
        if ($index >= $length || $json[$index] !== ']') throw new InvalidArgumentException('unterminated JSON array');
        ++$index;
    }

    private static function string(string $json, int &$index): string
    {
        $start = $index++;
        $length = strlen($json);
        while ($index < $length) {
            if ($json[$index] === '\\') $index += 2;
            elseif ($json[$index++] === '"') break;
        }
        return substr($json, $start, $index - $start);
    }

    private static function whitespace(string $json, int &$index): void
    {
        $length = strlen($json);
        while ($index < $length && str_contains(" \t\r\n", $json[$index])) ++$index;
    }
}
