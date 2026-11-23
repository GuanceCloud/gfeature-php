<?php

declare(strict_types=1);

namespace GFeature;

final class SnapshotNormalizer
{
    /**
     * Preserve numeric keys when encoding PHP maps as JSON objects.
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public static function withVariantObjects(array $snapshot, bool $wireMaps = false): array
    {
        if ($wireMaps && is_array($snapshot['segments'] ?? null) && array_is_list($snapshot['segments'])) {
            $snapshot['segments'] = (object) $snapshot['segments'];
        }
        if (!is_array($snapshot['flags'] ?? null)) return $snapshot;
        foreach ($snapshot['flags'] as $key => $flag) {
            if (!is_array($flag)) continue;
            if ($wireMaps && is_array($flag['metadata'] ?? null) && array_is_list($flag['metadata'])) {
                $snapshot['flags'][$key]['metadata'] = (object) $flag['metadata'];
            }
            $variants = $flag['variants'] ?? null;
            if (is_array($variants) && array_is_list($variants)) {
                $snapshot['flags'][$key]['variants'] = (object) $variants;
            }
        }

        if ($wireMaps && array_is_list($snapshot['flags'])) $snapshot['flags'] = (object) $snapshot['flags'];
        return $snapshot;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public static function normalize(array $source): array
    {
        $result = [
            'schemaVersion' => $source['schemaVersion'] ?? 0,
            'evaluatorVersion' => $source['evaluatorVersion'] ?? 0,
            'project' => $source['project'] ?? '',
            'environment' => $source['environment'] ?? '',
            'revision' => $source['revision'] ?? 0,
        ];
        foreach (['schemaVersion', 'evaluatorVersion', 'revision'] as $key) {
            $value = $result[$key];
            if (is_float($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value) {
                $result[$key] = (int) $value;
            }
        }
        self::optional($result, $source, 'etag');
        self::optional($result, $source, 'generatedAt');
        if (isset($source['segments']) && is_array($source['segments']) && $source['segments'] !== []) {
            $result['segments'] = array_map(self::normalizeSegment(...), $source['segments']);
        } elseif (array_key_exists('segments', $source) && !is_array($source['segments'])) {
            $result['segments'] = $source['segments'];
        }
        $result['flags'] = is_array($source['flags'] ?? null)
            ? array_map(self::normalizeFlag(...), $source['flags'])
            : ($source['flags'] ?? null);
        if (array_key_exists('integrity', $source)) {
            $result['integrity'] = self::normalizeIntegrity($source['integrity']);
        }

        return $result;
    }

    private static function normalizeSegment(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = ['key' => $value['key'] ?? ''];
        self::optionalList($result, $value, 'included');
        self::optionalList($result, $value, 'excluded');
        self::normalizedList($result, $value, 'conditions', self::normalizeCondition(...));

        return $result;
    }

    private static function normalizeFlag(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $variants = $value['variants'] ?? null;
        $result = [
            'key' => $value['key'] ?? '',
            'type' => $value['type'] ?? '',
            'enabled' => $value['enabled'] ?? false,
            'offVariant' => $value['offVariant'] ?? '',
            'variants' => $variants instanceof \stdClass ? (array) $variants : $variants,
        ];
        if (array_key_exists('forcedVariantKey', $value)) $result['forcedVariantKey'] = $value['forcedVariantKey'];
        self::normalizedList($result, $value, 'prerequisites', self::normalizePrerequisite(...));
        self::normalizedList($result, $value, 'rules', self::normalizeRule(...));
        if (isset($value['metadata']) && is_array($value['metadata']) && $value['metadata'] !== []) {
            $result['metadata'] = $value['metadata'];
        } elseif (array_key_exists('metadata', $value) && !is_array($value['metadata'])) {
            $result['metadata'] = $value['metadata'];
        }

        return $result;
    }

    private static function normalizeRule(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = ['id' => $value['id'] ?? ''];
        self::optional($result, $value, 'segment');
        if (isset($value['timeWindow']) && is_array($value['timeWindow'])) {
            $window = [];
            self::optional($window, $value['timeWindow'], 'start');
            self::optional($window, $value['timeWindow'], 'end');
            $result['timeWindow'] = $window;
        } elseif (array_key_exists('timeWindow', $value)) {
            $result['timeWindow'] = $value['timeWindow'];
        }
        self::normalizedList($result, $value, 'conditions', self::normalizeCondition(...));
        if (array_key_exists('conditionGroups', $value)) {
            $groups = $value['conditionGroups'];
            $result['conditionGroups'] = is_array($groups)
                ? array_map(static fn (mixed $group): mixed => is_array($group)
                    ? array_map(self::normalizeCondition(...), $group) : $group, $groups)
                : $groups;
        }
        if (array_key_exists('matchTrafficBps', $value)) {
            $result['matchTrafficBps'] = self::integralBps($value['matchTrafficBps']);
        }
        if (isset($value['serve'])) {
            $result['serve'] = is_array($value['serve']) ? ['variant' => $value['serve']['variant'] ?? ''] : $value['serve'];
        }
        self::normalizedList($result, $value, 'percentage', self::normalizeAllocation(...));

        return $result;
    }

    private static function normalizeCondition(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = ['attribute' => $value['attribute'] ?? '', 'operator' => $value['operator'] ?? ''];
        if (isset($value['value'])) {
            $result['value'] = $value['value'];
        }
        self::optionalList($result, $value, 'values');

        return $result;
    }

    private static function normalizePrerequisite(mixed $value): mixed
    {
        return is_array($value) ? ['flagKey' => $value['flagKey'] ?? '', 'variant' => $value['variant'] ?? ''] : $value;
    }

    private static function normalizeAllocation(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        return ['variant' => $value['variant'] ?? '', 'weight' => self::integralBps($value['weight'] ?? 0)];
    }

    private static function integralBps(mixed $value): mixed
    {
        if (is_float($value) && $value >= 0 && $value <= 10_000 && floor($value) === $value) {
            return (int) $value;
        }
        return $value;
    }

    private static function normalizeIntegrity(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $result = [
            'algorithm' => $value['algorithm'] ?? '',
            'canonicalization' => $value['canonicalization'] ?? '',
            'checksum' => $value['checksum'] ?? '',
        ];
        self::optional($result, $value, 'keyId');
        self::optional($result, $value, 'signatureAlgorithm');
        self::optional($result, $value, 'signature');

        return $result;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     */
    private static function optional(array &$target, array $source, string $key): void
    {
        if (isset($source[$key]) && $source[$key] !== '') {
            $target[$key] = $source[$key];
        }
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     */
    private static function optionalList(array &$target, array $source, string $key): void
    {
        if (isset($source[$key]) && is_array($source[$key]) && $source[$key] !== []) {
            $target[$key] = $source[$key];
        } elseif (array_key_exists($key, $source) && !is_array($source[$key])) {
            $target[$key] = $source[$key];
        }
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $source
     */
    private static function normalizedList(array &$target, array $source, string $key, callable $normalize): void
    {
        if (isset($source[$key]) && is_array($source[$key]) && $source[$key] !== []) {
            $target[$key] = array_map($normalize, $source[$key]);
        } elseif (array_key_exists($key, $source) && !is_array($source[$key])) {
            $target[$key] = $source[$key];
        }
    }
}
