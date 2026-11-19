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
        ++$index;
        $keys = [];
        self::whitespace($json, $index);
        while (($json[$index] ?? '') !== '}') {
            $raw = self::string($json, $index);
            $key = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (isset($keys[$key])) throw new InvalidArgumentException("duplicate JSON object key {$key}");
            $keys[$key] = true;
            self::whitespace($json, $index);
            ++$index;
            self::value($json, $index, $depth);
            self::whitespace($json, $index);
            if (($json[$index] ?? '') === ',') { ++$index; self::whitespace($json, $index); }
        }
        ++$index;
    }

    private static function array(string $json, int &$index, int $depth): void
    {
        if ($depth > 128) throw new InvalidArgumentException('JSON nesting exceeds depth 128');
        ++$index;
        self::whitespace($json, $index);
        while (($json[$index] ?? '') !== ']') {
            self::value($json, $index, $depth);
            self::whitespace($json, $index);
            if (($json[$index] ?? '') === ',') { ++$index; self::whitespace($json, $index); }
        }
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
