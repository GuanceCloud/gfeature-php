<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;

final class SnapshotShape
{
    private const SNAPSHOT = ['schemaVersion', 'evaluatorVersion', 'project', 'environment', 'revision', 'etag', 'generatedAt', 'segments', 'flags', 'integrity'];
    private const SEGMENT = ['key', 'included', 'excluded', 'conditions'];
    private const FLAG = ['key', 'type', 'enabled', 'offVariant', 'forcedVariantKey', 'variants', 'prerequisites', 'rules', 'metadata'];
    private const PREREQUISITE = ['flagKey', 'variant'];
    private const RULE = ['id', 'segment', 'timeWindow', 'conditions', 'conditionGroups', 'matchTrafficBps', 'serve', 'percentage'];
    private const WINDOW = ['start', 'end'];
    private const CONDITION = ['attribute', 'operator', 'value', 'values'];
    private const SERVE = ['variant'];
    private const ALLOCATION = ['variant', 'weight'];
    private const INTEGRITY = ['algorithm', 'canonicalization', 'checksum', 'keyId', 'signatureAlgorithm', 'signature'];

    /** @param array<string, mixed> $snapshot */
    public static function validate(array $snapshot): void
    {
        self::allowed($snapshot, self::SNAPSHOT, 'snapshot');
        self::entries($snapshot['segments'] ?? null, self::segment(...));
        self::entries($snapshot['flags'] ?? null, self::flag(...));
        self::shape($snapshot['integrity'] ?? null, self::INTEGRITY, 'integrity');
    }

    private static function segment(mixed $value): void
    {
        self::shape($value, self::SEGMENT, 'segment');
        if (is_array($value)) self::conditions($value['conditions'] ?? null);
    }

    private static function flag(mixed $value): void
    {
        self::shape($value, self::FLAG, 'flag');
        if (!is_array($value)) return;
        self::items($value['prerequisites'] ?? null, fn (mixed $entry) => self::shape($entry, self::PREREQUISITE, 'prerequisite'));
        self::items($value['rules'] ?? null, self::rule(...));
    }

    private static function rule(mixed $value): void
    {
        self::shape($value, self::RULE, 'rule');
        if (!is_array($value)) return;
        self::shape($value['timeWindow'] ?? null, self::WINDOW, 'time window');
        self::conditions($value['conditions'] ?? null);
        if (array_key_exists('conditions', $value) && array_key_exists('conditionGroups', $value)) {
            throw new InvalidArgumentException('conditions and conditionGroups cannot be combined');
        }
        self::items($value['conditionGroups'] ?? null, self::conditions(...));
        self::shape($value['serve'] ?? null, self::SERVE, 'serve');
        self::items($value['percentage'] ?? null, fn (mixed $entry) => self::shape($entry, self::ALLOCATION, 'allocation'));
    }

    private static function conditions(mixed $value): void
    {
        self::items($value, fn (mixed $entry) => self::shape($entry, self::CONDITION, 'condition'));
    }

    private static function entries(mixed $value, callable $visit): void
    {
        if (is_array($value)) foreach ($value as $entry) $visit($entry);
    }

    private static function items(mixed $value, callable $visit): void
    {
        if (is_array($value)) foreach ($value as $entry) $visit($entry);
    }

    /** @param list<string> $keys */
    private static function shape(mixed $value, array $keys, string $label): void
    {
        if (is_array($value)) self::allowed($value, $keys, $label);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param list<string> $keys
     */
    private static function allowed(array $value, array $keys, string $label): void
    {
        foreach (array_keys($value) as $key) {
            if (!is_string($key) || !in_array($key, $keys, true)) {
                throw new InvalidArgumentException("{$label} contains unknown field {$key}");
            }
        }
    }
}
