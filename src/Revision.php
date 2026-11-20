<?php

declare(strict_types=1);

namespace GFeature;

final class Revision
{
    public static function same(Snapshot $current, Snapshot $candidate): bool
    {
        if ($current->etag() !== '' && $current->etag() !== $candidate->etag()) {
            return false;
        }
        $withoutEtag = $current->etag() === '';

        return $current->canonicalPayload($withoutEtag) === $candidate->canonicalPayload($withoutEtag);
    }

    /** @return list<string> */
    public static function changedFlags(Snapshot $current, Snapshot $candidate): array
    {
        $left = $current->data();
        $right = $candidate->data();
        $leftSegments = $left['segments'] ?? [];
        $rightSegments = $right['segments'] ?? [];
        $changedSegments = [];
        foreach (array_unique([...array_keys($leftSegments), ...array_keys($rightSegments)]) as $key) {
            if (!Evaluator::jsonEqual($leftSegments[$key] ?? null, $rightSegments[$key] ?? null)) {
                $changedSegments[(string) $key] = true;
            }
        }
        $changed = [];
        foreach (array_unique([...array_keys($left['flags']), ...array_keys($right['flags'])]) as $key) {
            if (!Evaluator::jsonEqual($left['flags'][$key] ?? null, $right['flags'][$key] ?? null)) {
                $changed[] = (string) $key;
                continue;
            }
            foreach (($right['flags'][$key]['rules'] ?? []) as $rule) {
                if (isset($changedSegments[$rule['segment'] ?? ''])) {
                    $changed[] = (string) $key;
                    break;
                }
            }
        }
        self::addPrerequisiteDependents($changed, $left['flags'], $right['flags']);
        sort($changed);

        return $changed;
    }

    /**
     * @param list<string> $changed
     * @param array<string, array<string, mixed>> ...$flagSets
     */
    private static function addPrerequisiteDependents(array &$changed, array ...$flagSets): void
    {
        $reverse = [];
        foreach ($flagSets as $flags) {
            foreach ($flags as $dependent => $flag) {
                foreach (($flag['prerequisites'] ?? []) as $prerequisite) {
                    $reverse[$prerequisite['flagKey']][$dependent] = true;
                }
            }
        }
        $seen = array_fill_keys($changed, true);
        for ($index = 0; $index < count($changed); ++$index) {
            foreach (array_keys($reverse[$changed[$index]] ?? []) as $dependent) {
                if (!isset($seen[$dependent])) {
                    $seen[$dependent] = true;
                    $changed[] = $dependent;
                }
            }
        }
    }
}
