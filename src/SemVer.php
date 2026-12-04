<?php

declare(strict_types=1);

namespace GFeature;

/** @internal */
final class SemVer
{
    public const OPERATORS = [
        'semver_equals', 'semver_not_equals', 'semver_less_than', 'semver_less_or_equal',
        'semver_greater_than', 'semver_greater_or_equal',
    ];

    /**
     * @param list<string> $core
     * @param list<string> $prerelease
     */
    private function __construct(private array $core, private array $prerelease)
    {
    }

    public static function parse(mixed $value): ?self
    {
        if (!is_string($value) || preg_match(
            '/\A([0-9]++(?:\.[0-9]++)*+)(?:-([A-Za-z0-9-]++(?:\.[A-Za-z0-9-]++)*+))?'
            . '(?:\+[A-Za-z0-9-]++(?:\.[A-Za-z0-9-]++)*+)?\z/',
            $value,
            $parts,
        ) !== 1) {
            return null;
        }
        $core = explode('.', $parts[1]);
        $pre = isset($parts[2]) ? explode('.', $parts[2]) : [];
        foreach (array_merge($core, $pre) as $id) {
            if (strlen($id) > 1 && $id[0] === '0' && self::numeric($id)) {
                return null;
            }
        }
        while (end($core) === '0') {
            array_pop($core);
        }
        return new self($core, $pre);
    }

    private static function numeric(string $id): bool
    {
        return strspn($id, '0123456789') === strlen($id);
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function compareParts(array $left, array $right): int
    {
        $count = min(count($left), count($right));
        for ($i = 0; $i < $count; $i++) {
            $a = $left[$i];
            $b = $right[$i];
            $numeric = self::numeric($a);
            if ($numeric !== self::numeric($b)) {
                return $numeric ? -1 : 1;
            }
            if ($numeric && strlen($a) !== strlen($b)) {
                return strlen($a) <=> strlen($b);
            }
            $order = strcmp($a, $b);
            if ($order !== 0) {
                return $order;
            }
        }
        return count($left) <=> count($right);
    }

    private function compare(self $other): int
    {
        $order = self::compareParts($this->core, $other->core);
        if ($order !== 0) {
            return $order;
        }
        if ($this->prerelease === [] || $other->prerelease === []) {
            return count($other->prerelease) <=> count($this->prerelease);
        }
        return self::compareParts($this->prerelease, $other->prerelease);
    }

    public static function matches(string $operator, mixed $actual, mixed $expected): bool
    {
        $left = self::parse($actual);
        $right = self::parse($expected);
        if ($left === null || $right === null) {
            return false;
        }
        $order = $left->compare($right);
        return match ($operator) {
            'semver_equals' => $order === 0,
            'semver_not_equals' => $order !== 0,
            'semver_less_than' => $order < 0,
            'semver_less_or_equal' => $order <= 0,
            'semver_greater_than' => $order > 0,
            'semver_greater_or_equal' => $order >= 0,
            default => false,
        };
    }
}
