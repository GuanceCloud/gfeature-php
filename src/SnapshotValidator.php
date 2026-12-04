<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class SnapshotValidator
{
    public const MAX_PREREQUISITE_DEPTH = 64;
    public const MAX_JSON_NODES = 100_000;
    private const OPERATORS = [
        ...SemVer::OPERATORS,
        'equals', 'not_equals', 'starts_with', 'ends_with', 'greater_than',
        'greater_or_equal', 'less_than', 'less_or_equal', 'in', 'not_in', 'exists',
    ];

    /** @param array<string, mixed> $snapshot */
    public static function validate(array $snapshot): void
    {
        $schema = $snapshot['schemaVersion'] ?? null;
        if ($schema !== Version::SNAPSHOT_SCHEMA) {
            throw new InvalidArgumentException('unsupported snapshot schema version');
        }
        if (($snapshot['evaluatorVersion'] ?? null) !== Version::EVALUATOR) {
            throw new InvalidArgumentException('unsupported evaluator version');
        }
        if (!is_string($snapshot['project'] ?? null) || $snapshot['project'] === '' || !is_string($snapshot['environment'] ?? null) || $snapshot['environment'] === '') {
            throw new InvalidArgumentException('project and environment are required');
        }
        if (!is_int($snapshot['revision'] ?? null) || $snapshot['revision'] < 1 || $snapshot['revision'] > 9_007_199_254_740_991) {
            throw new InvalidArgumentException('revision must be a positive interoperable integer');
        }
        if (isset($snapshot['etag']) && (!is_string($snapshot['etag']) || str_contains($snapshot['etag'], "\r") || str_contains($snapshot['etag'], "\n"))) {
            throw new InvalidArgumentException('etag contains a newline');
        }
        if (!self::validJson($snapshot)) {
            throw new InvalidArgumentException('snapshot contains non-interoperable JSON');
        }
        if (array_key_exists('generatedAt', $snapshot)) {
            $generatedAt = self::parseDate($snapshot['generatedAt'], 'generated at');
            if ($generatedAt > new DateTimeImmutable('+5 minutes', new DateTimeZone('UTC'))) {
                throw new InvalidArgumentException('generated at is too far in the future');
            }
        }
        if (is_array($snapshot['integrity'] ?? null) && ($snapshot['integrity']['signature'] ?? '') !== '' && !array_key_exists('generatedAt', $snapshot)) {
            throw new InvalidArgumentException('signed snapshot requires generated at');
        }
        if (!is_array($snapshot['flags'] ?? null) || $snapshot['flags'] === []) {
            throw new InvalidArgumentException('snapshot must contain at least one flag');
        }
        $segments = $snapshot['segments'] ?? [];
        if (!is_array($segments)) {
            throw new InvalidArgumentException('segments must be an object');
        }
        foreach ($segments as $key => $segment) {
            self::segment((string) $key, $segment);
        }
        foreach ($snapshot['flags'] as $key => $flag) {
            self::flag((string) $key, $flag, $snapshot['flags'], $segments);
        }
        self::prerequisiteGraph($snapshot['flags']);
        self::integrity($snapshot['integrity'] ?? null);
    }

    public static function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'boolean' => is_bool($value),
            'string' => is_string($value) && self::isString($value),
            'number' => self::isNumber($value),
            'object' => is_array($value) && self::validJson($value),
            default => false,
        };
    }

    public static function matchesRuntimeType(mixed $value, string $type): bool
    {
        return match ($type) {
            'boolean' => is_bool($value),
            'string' => is_string($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'object' => is_array($value),
            default => false,
        };
    }

    private static function segment(string $key, mixed $segment): void
    {
        if ($key === '' || !is_array($segment) || ($segment['key'] ?? null) !== $key) {
            throw new InvalidArgumentException("segment key mismatch for {$key}");
        }
        $included = $segment['included'] ?? [];
        $excluded = $segment['excluded'] ?? [];
        $conditions = $segment['conditions'] ?? [];
        if (!self::stringList($included) || !self::stringList($excluded)) {
            throw new InvalidArgumentException("segment {$key} contains an invalid target key");
        }
        if ($included === [] && $excluded === [] && $conditions === []) {
            throw new InvalidArgumentException("segment {$key} has no matching criteria");
        }
        $includedTargets = [];
        foreach ($included as $target) {
            $includedTargets["target:{$target}"] = true;
        }
        foreach ($excluded as $target) {
            if (isset($includedTargets["target:{$target}"])) {
                throw new InvalidArgumentException("segment {$key} both includes and excludes a target");
            }
        }
        if (!is_array($conditions)) {
            throw new InvalidArgumentException("segment {$key} conditions must be an array");
        }
        foreach ($conditions as $condition) {
            self::condition($condition);
        }
    }

    /**
     * @param array<string, mixed> $flags
     * @param array<string, mixed> $segments
     */
    private static function flag(string $key, mixed $flag, array $flags, array $segments): void
    {
        if ($key === '' || !is_array($flag) || ($flag['key'] ?? null) !== $key) {
            throw new InvalidArgumentException("flag key mismatch for {$key}");
        }
        $type = $flag['type'] ?? null;
        if (!is_string($type) || !in_array($type, ['boolean', 'string', 'number', 'object'], true)) {
            throw new InvalidArgumentException("flag {$key} has unsupported type");
        }
        if (!is_bool($flag['enabled'] ?? null)) {
            throw new InvalidArgumentException("flag {$key} enabled must be boolean");
        }
        $variants = $flag['variants'] ?? null;
        if (!is_array($variants) || $variants === []) {
            throw new InvalidArgumentException("flag {$key} has no variants");
        }
        $offVariant = $flag['offVariant'] ?? null;
        if (!is_string($offVariant) || !array_key_exists($offVariant, $variants)) {
            throw new InvalidArgumentException("flag {$key} references a missing off variant");
        }
        if (array_key_exists('forcedVariantKey', $flag)) {
            $forced = $flag['forcedVariantKey'];
            if (!is_string($forced) || $forced === '' || !array_key_exists($forced, $variants)) {
                throw new InvalidArgumentException('forcedVariantKey must reference an existing variant');
            }
        }
        foreach ($variants as $value) {
            if (!self::matchesType($value, $type)) {
                throw new InvalidArgumentException("flag {$key} variant does not match type {$type}");
            }
        }
        $prerequisites = $flag['prerequisites'] ?? [];
        if (!is_array($prerequisites)) {
            throw new InvalidArgumentException("flag {$key} prerequisites must be an array");
        }
        foreach ($prerequisites as $prerequisite) {
            $dependencyKey = is_array($prerequisite) ? ($prerequisite['flagKey'] ?? null) : null;
            $variant = is_array($prerequisite) ? ($prerequisite['variant'] ?? null) : null;
            if (!is_string($dependencyKey) || !is_string($variant) || !isset($flags[$dependencyKey]) || !is_array($flags[$dependencyKey]) || !array_key_exists($variant, $flags[$dependencyKey]['variants'] ?? [])) {
                throw new InvalidArgumentException("flag {$key} has an invalid prerequisite");
            }
        }
        $rules = $flag['rules'] ?? [];
        if (!is_array($rules)) {
            throw new InvalidArgumentException("flag {$key} rules must be an array");
        }
        $ids = [];
        foreach ($rules as $index => $rule) {
            self::rule($key, (int) $index, $flag, $rule, $segments, $ids);
        }
        $metadata = $flag['metadata'] ?? [];
        if (!is_array($metadata) || array_filter($metadata, static fn (mixed $value): bool => !is_bool($value) && !is_string($value) && !self::isNumber($value)) !== []) {
            throw new InvalidArgumentException("flag {$key} metadata has unsupported value type");
        }
    }

    /**
     * @param array<string, mixed> $flag
     * @param array<string, mixed> $segments
     * @param array<string, true> $ids
     */
    private static function rule(string $flagKey, int $index, array $flag, mixed $rule, array $segments, array &$ids): void
    {
        $id = is_array($rule) ? ($rule['id'] ?? null) : null;
        if (!is_string($id) || $id === '' || isset($ids[$id])) {
            throw new InvalidArgumentException("flag {$flagKey} rule {$index} has an invalid id");
        }
        $ids[$id] = true;
        $segment = $rule['segment'] ?? null;
        if ($segment !== null && !is_string($segment)) {
            throw new InvalidArgumentException("flag {$flagKey} rule {$id} has invalid segment");
        }
        if ($segment !== null && $segment !== '' && !array_key_exists($segment, $segments)) {
            throw new InvalidArgumentException("flag {$flagKey} rule references missing segment");
        }
        self::timeWindow($rule['timeWindow'] ?? null);
        $serve = $rule['serve'] ?? null;
        $percentage = $rule['percentage'] ?? [];
        if ($serve !== null && $percentage !== []) {
            throw new InvalidArgumentException("flag {$flagKey} rule has both actions");
        }
        if ($serve === null && $percentage === []) {
            throw new InvalidArgumentException("flag {$flagKey} rule has no action");
        }
        if ($serve !== null && (!is_array($serve) || !is_string($serve['variant'] ?? null) || !array_key_exists($serve['variant'], $flag['variants']))) {
            throw new InvalidArgumentException("flag {$flagKey} rule has invalid variant");
        }
        if (!is_array($percentage)) {
            throw new InvalidArgumentException('percentage must be an array');
        }
        $total = 0;
        foreach ($percentage as $allocation) {
            if (!is_array($allocation) || !is_int($allocation['weight'] ?? null) || $allocation['weight'] < 0 || $allocation['weight'] > 10_000 || !is_string($allocation['variant'] ?? null) || !array_key_exists($allocation['variant'], $flag['variants'])) {
                throw new InvalidArgumentException('percentage allocation is invalid');
            }
            $total += $allocation['weight'];
        }
        if ($percentage !== [] && $total !== 10_000) {
            throw new InvalidArgumentException("percentage total is {$total}, want 10000");
        }
        $conditions = $rule['conditions'] ?? [];
        if (!is_array($conditions)) {
            throw new InvalidArgumentException('rule conditions must be an array');
        }
        foreach ($conditions as $condition) {
            self::condition($condition);
        }
        if (array_key_exists('matchTrafficBps', $rule)) {
            $exposure = $rule['matchTrafficBps'];
            if (!is_int($exposure) || $exposure < 0 || $exposure > 10_000) {
                throw new InvalidArgumentException('matchTrafficBps must be an integer between 0 and 10000');
            }
        }
        if (array_key_exists('conditionGroups', $rule)) {
            $groups = $rule['conditionGroups'];
            if (array_key_exists('conditions', $rule) || !is_array($groups) || !array_is_list($groups)) {
                throw new InvalidArgumentException('conditionGroups must be an array and cannot be combined with conditions');
            }
            foreach ($groups as $group) {
                if (!is_array($group) || !array_is_list($group) || $group === []) {
                    throw new InvalidArgumentException('condition group must be a non-empty array');
                }
                foreach ($group as $condition) {
                    self::condition($condition);
                }
            }
        }
    }

    private static function condition(mixed $condition): void
    {
        $attribute = is_array($condition) ? ($condition['attribute'] ?? null) : null;
        $operator = is_array($condition) ? ($condition['operator'] ?? null) : null;
        if (!is_string($attribute) || $attribute === '' || !is_string($operator) || !in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException('condition has an invalid attribute or operator');
        }
        if (in_array($operator, SemVer::OPERATORS, true) && SemVer::parse($condition['value'] ?? null) === null) {
            throw new InvalidArgumentException("operator {$operator} requires a valid version string");
        }
        if (in_array($operator, ['equals', 'not_equals'], true) && !isset($condition['value'])) {
            throw new InvalidArgumentException("operator {$operator} requires value");
        }
        if (in_array($operator, ['starts_with', 'ends_with'], true) && !is_string($condition['value'] ?? null)) {
            throw new InvalidArgumentException("operator {$operator} requires a string value");
        }
        if (in_array($operator, ['greater_than', 'greater_or_equal', 'less_than', 'less_or_equal'], true) && !self::isNumber($condition['value'] ?? null)) {
            throw new InvalidArgumentException("operator {$operator} requires a numeric value");
        }
        if (in_array($operator, ['in', 'not_in'], true) && (!isset($condition['values']) || !is_array($condition['values']) || $condition['values'] === [])) {
            throw new InvalidArgumentException("operator {$operator} requires values");
        }
        if (array_key_exists('value', $condition) && !self::validJson($condition['value'])) {
            throw new InvalidArgumentException('condition value is invalid JSON');
        }
        if (isset($condition['values']) && (!is_array($condition['values']) || !self::validJson($condition['values']))) {
            throw new InvalidArgumentException('condition values are invalid JSON');
        }
    }

    private static function timeWindow(mixed $window): void
    {
        if ($window === null) {
            return;
        }
        if (!is_array($window) || (!isset($window['start']) && !isset($window['end']))) {
            throw new InvalidArgumentException('time window requires start or end');
        }
        $start = isset($window['start']) ? self::parseDate($window['start'], 'time window start') : null;
        $end = isset($window['end']) ? self::parseDate($window['end'], 'time window end') : null;
        if ($start !== null && $end !== null && $start >= $end) {
            throw new InvalidArgumentException('time window start must be before end');
        }
    }

    /** @param array<string, mixed> $flags */
    private static function prerequisiteGraph(array $flags): void
    {
        $state = [];
        $depths = [];
        $visit = function (string $key, int $pathDepth) use (&$visit, &$state, &$depths, $flags): int {
            if ($pathDepth > self::MAX_PREREQUISITE_DEPTH) {
                throw new InvalidArgumentException('flag prerequisite chain exceeds maximum depth');
            }
            if (($state[$key] ?? 0) === 1) {
                throw new InvalidArgumentException("flag prerequisite cycle includes {$key}");
            }
            if (($state[$key] ?? 0) === 2) {
                return $depths[$key];
            }
            $state[$key] = 1;
            $depth = 1;
            foreach (($flags[$key]['prerequisites'] ?? []) as $prerequisite) {
                $depth = max($depth, $visit($prerequisite['flagKey'], $pathDepth + 1) + 1);
            }
            if ($depth > self::MAX_PREREQUISITE_DEPTH) {
                throw new InvalidArgumentException('flag prerequisite chain exceeds maximum depth');
            }
            $state[$key] = 2;
            $depths[$key] = $depth;

            return $depth;
        };
        foreach (array_keys($flags) as $key) {
            $visit((string) $key, 1);
        }
    }

    private static function integrity(mixed $integrity): void
    {
        if ($integrity === null) {
            return;
        }
        if (!is_array($integrity) || ($integrity['algorithm'] ?? null) !== 'sha256' || ($integrity['canonicalization'] ?? null) !== 'JCS') {
            throw new InvalidArgumentException('unsupported snapshot integrity metadata');
        }
        $checksum = $integrity['checksum'] ?? null;
        if (!is_string($checksum) || preg_match('/^[0-9a-f]{64}$/', $checksum) !== 1) {
            throw new InvalidArgumentException('snapshot checksum must be a SHA-256 hex digest');
        }
        $signature = $integrity['signature'] ?? '';
        if (!is_string($signature) || (isset($integrity['keyId']) && !is_string($integrity['keyId'])) || (isset($integrity['signatureAlgorithm']) && !is_string($integrity['signatureAlgorithm']))) {
            throw new InvalidArgumentException('snapshot signature metadata must be strings');
        }
        if ($signature === '') {
            if (($integrity['keyId'] ?? '') !== '' || ($integrity['signatureAlgorithm'] ?? '') !== '') {
                throw new InvalidArgumentException('snapshot signature metadata requires a signature');
            }
            return;
        }
        $decoded = base64_decode($signature, true);
        if (($integrity['keyId'] ?? '') === '' || ($integrity['signatureAlgorithm'] ?? '') !== 'ed25519' || $decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new InvalidArgumentException('snapshot signature is not valid Ed25519 metadata');
        }
    }

    public static function parseDate(mixed $value, string $label): DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-](\d{2}):(\d{2}))$/D', $value, $parts) !== 1) {
            throw new InvalidArgumentException("{$label} must be RFC3339 with timezone");
        }
        if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[1] < 1 || (int) $parts[4] > 23 || (int) $parts[5] > 59
            || (int) $parts[6] > 59 || (isset($parts[7]) && (int) $parts[7] > 23)
            || (isset($parts[8]) && (int) $parts[8] > 59)) {
            throw new InvalidArgumentException("{$label} must be RFC3339");
        }
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable $error) {
            throw new InvalidArgumentException("{$label} must be RFC3339", previous: $error);
        }
    }

    public static function isNumber(mixed $value): bool
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            return false;
        }
        $number = (float) $value;

        return floor($number) !== $number || abs($number) <= 9_007_199_254_740_991;
    }

    public static function isString(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8');
    }

    private static function stringList(mixed $value): bool
    {
        return is_array($value) && array_filter($value, static fn (mixed $entry): bool => !is_string($entry) || $entry === '') === [];
    }

    public static function validJson(mixed $value): bool
    {
        $remaining = self::MAX_JSON_NODES;
        $activeObjects = [];

        return self::validJsonAt($value, 0, $remaining, $activeObjects);
    }

    public static function withinJsonBudget(mixed $value): bool
    {
        $remaining = self::MAX_JSON_NODES;
        $activeObjects = [];

        return self::withinJsonBudgetAt($value, 0, $remaining, $activeObjects);
    }

    /** @param array<int, true> $activeObjects */
    private static function withinJsonBudgetAt(mixed $value, int $depth, int &$remaining, array &$activeObjects): bool
    {
        if ($depth > 128 || $remaining === 0) {
            return false;
        }
        --$remaining;
        if (!is_array($value) && !$value instanceof \stdClass) {
            return true;
        }
        if ($value instanceof \stdClass) {
            $identity = spl_object_id($value);
            if (isset($activeObjects[$identity])) {
                return false;
            }
            $activeObjects[$identity] = true;
            foreach (get_object_vars($value) as $entry) {
                if (!self::withinJsonBudgetAt($entry, $depth + 1, $remaining, $activeObjects)) {
                    unset($activeObjects[$identity]);

                    return false;
                }
            }
            unset($activeObjects[$identity]);

            return true;
        }
        foreach ($value as $entry) {
            if (!self::withinJsonBudgetAt($entry, $depth + 1, $remaining, $activeObjects)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, true> $activeObjects */
    private static function validJsonAt(mixed $value, int $depth, int &$remaining, array &$activeObjects): bool
    {
        if ($depth > 128 || $remaining === 0) {
            return false;
        }
        --$remaining;
        if ($value === null || is_bool($value) || self::isString($value) || self::isNumber($value)) {
            return true;
        }
        if ($value instanceof \stdClass) {
            $identity = spl_object_id($value);
            if (isset($activeObjects[$identity])) {
                return false;
            }
            $activeObjects[$identity] = true;
            foreach (get_object_vars($value) as $key => $entry) {
                if (!self::isString((string) $key) || !self::validJsonAt($entry, $depth + 1, $remaining, $activeObjects)) {
                    unset($activeObjects[$identity]);

                    return false;
                }
            }
            unset($activeObjects[$identity]);

            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $key => $entry) {
            if (is_string($key) && !self::isString($key)) {
                return false;
            }
            if (!self::validJsonAt($entry, $depth + 1, $remaining, $activeObjects)) {
                return false;
            }
        }

        return true;
    }
}
