<?php

declare(strict_types=1);

namespace GFeature;

final class SnapshotNormalizer
{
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
        $result = [
            'key' => $value['key'] ?? '',
            'type' => $value['type'] ?? '',
            'enabled' => $value['enabled'] ?? false,
            'offVariant' => $value['offVariant'] ?? '',
            'variants' => $value['variants'] ?? null,
        ];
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
        return is_array($value) ? ['variant' => $value['variant'] ?? '', 'weight' => $value['weight'] ?? 0] : $value;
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
