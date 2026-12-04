<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use DateTimeZone;

final class Evaluator
{
    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $context
     */
    public static function evaluate(array $snapshot, string $flagKey, mixed $defaultValue, array $context = [], ?DateTimeImmutable $now = null): Resolution
    {
        $memo = [];
        /** @var array<string, bool> $segmentMemo */
        $segmentMemo = [];

        return self::flag($snapshot, $flagKey, $defaultValue, $context, $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')), [], $memo, $segmentMemo);
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $context
     * @param array<string, true> $visiting
     * @param array<string, Resolution> $memo
     * @param array<string, bool> $segmentMemo
     */
    private static function flag(array $snapshot, string $flagKey, mixed $defaultValue, array $context, DateTimeImmutable $now, array $visiting, array &$memo, array &$segmentMemo): Resolution
    {
        $flag = $snapshot['flags'][$flagKey] ?? null;
        if (!is_array($flag)) {
            return Resolution::error($defaultValue, 'FLAG_NOT_FOUND', "flag {$flagKey} was not found");
        }
        if (!SnapshotValidator::matchesRuntimeType($defaultValue, $flag['type'])) {
            return Resolution::error($defaultValue, 'TYPE_MISMATCH', "default value for {$flagKey} does not match {$flag['type']}");
        }
        if (isset($visiting[$flagKey])) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', "flag prerequisite cycle reached {$flagKey}");
        }
        if (count($visiting) >= SnapshotValidator::MAX_PREREQUISITE_DEPTH) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', 'flag prerequisite chain exceeds maximum depth');
        }
        if (isset($memo[$flagKey])) {
            return $memo[$flagKey];
        }
        if (!$flag['enabled']) {
            return self::remember($memo, $flagKey, self::variant($snapshot, $flag, $flag['offVariant'], 'DISABLED'));
        }
        if (isset($flag['forcedVariantKey'])) {
            $resolution = self::variant($snapshot, $flag, $flag['forcedVariantKey'], 'STATIC');
            if ($resolution->errorCode === '') $resolution->metadata['gfeature.override'] = true;
            return self::remember($memo, $flagKey, $resolution);
        }

        $visiting[$flagKey] = true;
        foreach (($flag['prerequisites'] ?? []) as $prerequisite) {
            $dependencyKey = $prerequisite['flagKey'];
            $dependency = $snapshot['flags'][$dependencyKey] ?? null;
            if (!is_array($dependency)) {
                return self::remember($memo, $flagKey, Resolution::error($defaultValue, 'PARSE_ERROR', "prerequisite flag {$dependencyKey} is missing"));
            }
            $dependencyDefault = $dependency['variants'][$dependency['offVariant']];
            $result = self::flag($snapshot, $dependencyKey, $dependencyDefault, $context, $now, $visiting, $memo, $segmentMemo);
            if ($result->errorCode !== '' || $result->variant !== $prerequisite['variant']) {
                $resolution = self::variant($snapshot, $flag, $flag['offVariant'], 'PREREQUISITE_FAILED');
                $resolution->metadata['gfeature.prerequisite_flag'] = $dependencyKey;
                $resolution->metadata['gfeature.prerequisite_variant'] = $prerequisite['variant'];

                return self::remember($memo, $flagKey, $resolution);
            }
        }
        $subject = $context['targetingKey'] ?? null;
        $targetingKey = is_string($subject) ? $subject : '';
        foreach (($flag['rules'] ?? []) as $rule) {
            if (!self::timeWindow($rule['timeWindow'] ?? null, $now)) {
                continue;
            }
            /** @var string $segmentKey */
            $segmentKey = $rule['segment'] ?? '';
            if ($segmentKey !== '') {
                if (!array_key_exists($segmentKey, $segmentMemo)) {
                    $segmentMemo[$segmentKey] = self::segment($snapshot['segments'][$segmentKey], $context);
                }
                if (!$segmentMemo[$segmentKey]) {
                    continue;
                }
            }
            if (!self::ruleMatches($rule, $context)
                    || !self::inRollout($flagKey, $targetingKey, $rule['matchTrafficBps'] ?? 10_000)) {
                continue;
            }
            if (isset($rule['serve'])) {
                return self::remember($memo, $flagKey, self::variant($snapshot, $flag, $rule['serve']['variant'], 'TARGETING_MATCH', $rule['id']));
            }
            $percentage = $rule['percentage'] ?? [];
            if ($percentage !== [] && $targetingKey !== '') {
                return self::remember($memo, $flagKey, self::variant($snapshot, $flag, self::split($flagKey, $targetingKey, $percentage), 'SPLIT', $rule['id']));
            }
        }

        return self::remember($memo, $flagKey, self::variant($snapshot, $flag, $flag['offVariant'], 'DEFAULT'));
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $context
     */
    private static function ruleMatches(array $rule, array $context): bool
    {
        $groups = $rule['conditionGroups'] ?? [];
        if ($groups === []) return self::conditions($rule['conditions'] ?? [], $context);
        foreach ($groups as $group) {
            if (self::conditions($group, $context)) return true;
        }
        return false;
    }

    private static function inRollout(string $flagKey, string $targetingKey, int $exposure): bool
    {
        return $exposure === 10_000 || ($exposure > 0 && $targetingKey !== ''
            && self::bucket("{$flagKey}:exposure:{$targetingKey}") < $exposure);
    }

    /** @param array<string, Resolution> $memo */
    private static function remember(array &$memo, string $flagKey, Resolution $resolution): Resolution
    {
        $memo[$flagKey] = $resolution;

        return $resolution;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $flag
     */
    private static function variant(array $snapshot, array $flag, string $variant, string $reason, string $ruleId = ''): Resolution
    {
        if (!array_key_exists($variant, $flag['variants'])) {
            return Resolution::error(null, 'PARSE_ERROR', "variant {$variant} is missing from flag {$flag['key']}");
        }
        $metadata = $flag['metadata'] ?? [];
        $metadata['gfeature.snapshot_revision'] = $snapshot['revision'];
        $metadata['gfeature.source'] = 'snapshot';
        if ($ruleId !== '') {
            $metadata['gfeature.rule_id'] = $ruleId;
        }

        return new Resolution($flag['variants'][$variant], $variant, $reason, metadata: $metadata);
    }

    /**
     * @param array<string, mixed> $segment
     * @param array<string, mixed> $context
     */
    private static function segment(array $segment, array $context): bool
    {
        $targetingKey = $context['targetingKey'] ?? null;
        if (is_string($targetingKey) && in_array($targetingKey, $segment['excluded'] ?? [], true)) {
            return false;
        }
        if (is_string($targetingKey) && in_array($targetingKey, $segment['included'] ?? [], true)) {
            return true;
        }
        $conditions = $segment['conditions'] ?? [];

        return $conditions !== [] ? self::conditions($conditions, $context) : ($segment['included'] ?? []) === [];
    }

    private static function timeWindow(mixed $window, DateTimeImmutable $now): bool
    {
        if (!is_array($window)) {
            return true;
        }
        if (isset($window['start']) && $now < SnapshotValidator::parseDate($window['start'], 'time window start')) {
            return false;
        }

        return !isset($window['end']) || $now < SnapshotValidator::parseDate($window['end'], 'time window end');
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @param array<string, mixed> $context
     */
    private static function conditions(array $conditions, array $context): bool
    {
        foreach ($conditions as $condition) {
            if (!self::condition($condition, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $condition
     * @param array<string, mixed> $context
     */
    private static function condition(array $condition, array $context): bool
    {
        $attribute = $condition['attribute'];
        $operator = $condition['operator'];
        $exists = array_key_exists($attribute, $context) && $context[$attribute] !== null;
        if ($operator === 'exists') {
            return $exists;
        }
        if (!$exists) {
            return false;
        }
        $left = $context[$attribute];
        $right = $condition['value'] ?? null;

        if (in_array($operator, SemVer::OPERATORS, true)) {
            return SemVer::matches($operator, $left, $right);
        }
        return match ($operator) {
            'equals' => self::jsonEqual($left, $right),
            'not_equals' => !self::jsonEqual($left, $right),
            'in' => self::in($left, $condition['values'] ?? []),
            'not_in' => !self::in($left, $condition['values'] ?? []),
            'starts_with' => is_string($left) && is_string($right) && str_starts_with($left, $right),
            'ends_with' => is_string($left) && is_string($right) && str_ends_with($left, $right),
            'greater_than' => self::numbers($left, $right) && $left > $right,
            'greater_or_equal' => self::numbers($left, $right) && $left >= $right,
            'less_than' => self::numbers($left, $right) && $left < $right,
            'less_or_equal' => self::numbers($left, $right) && $left <= $right,
            default => false,
        };
    }

    /** @param list<mixed> $values */
    private static function in(mixed $left, array $values): bool
    {
        foreach ($values as $value) {
            if (self::jsonEqual($left, $value)) {
                return true;
            }
        }

        return false;
    }

    public static function jsonEqual(mixed $left, mixed $right): bool
    {
        if (self::numbers($left, $right)) {
            return (float) $left === (float) $right;
        }
        $leftIsList = is_array($left) && array_is_list($left);
        $rightIsList = is_array($right) && array_is_list($right);
        if ($leftIsList !== $rightIsList) {
            return false;
        }
        if ($left instanceof \stdClass) {
            $left = get_object_vars($left);
        }
        if ($right instanceof \stdClass) {
            $right = get_object_vars($right);
        }
        if (!is_array($left) || !is_array($right)) {
            return $left === $right;
        }
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !self::jsonEqual($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    private static function numbers(mixed $left, mixed $right): bool
    {
        return (is_int($left) || is_float($left)) && (is_int($right) || is_float($right));
    }

    private static function bucket(string $input): int
    {
        $bytes = unpack('C*', substr(hash('sha256', $input, true), 0, 8));
        if ($bytes === false) {
            throw new \RuntimeException('failed to calculate percentage bucket');
        }
        $bucket = 0;
        foreach ($bytes as $byte) {
            $bucket = ($bucket * 256 + $byte) % 10_000;
        }
        return $bucket;
    }

    /** @param list<array{variant: string, weight: int}> $allocations */
    private static function split(string $flagKey, string $targetingKey, array $allocations): string
    {
        if ($allocations === []) {
            throw new \InvalidArgumentException('percentage allocation must not be empty');
        }
        $bucket = self::bucket("{$flagKey}:{$targetingKey}");
        $total = 0;
        foreach ($allocations as $allocation) {
            $total += $allocation['weight'];
            if ($bucket < $total) {
                return $allocation['variant'];
            }
        }

        $last = end($allocations);
        if ($last === false) {
            throw new \RuntimeException('percentage allocation must not be empty');
        }

        return $last['variant'];
    }
}
