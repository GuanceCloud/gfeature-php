<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final class Snapshot
{
    /** @var array<string, mixed> */
    private array $data;
    private \stdClass $document;

    /** @param array<string, mixed>|string $source */
    public function __construct(array|string $source, ?object $document = null)
    {
        if (is_array($source)) {
            if (!SnapshotValidator::withinJsonBudget($source)) {
                throw new InvalidArgumentException('snapshot exceeds JSON node or interoperability limits');
            }
            $source = Jcs::wireJson(SnapshotNormalizer::withVariantObjects($source, wireMaps: true));
        }
        if ($document !== null) {
            if (!SnapshotValidator::validJson($document)) {
                throw new InvalidArgumentException('invalid snapshot document');
            }
            $wire = Jcs::wireJson($document);
            if (json_decode($wire, true, 129, JSON_THROW_ON_ERROR) !== json_decode($source, true, 129, JSON_THROW_ON_ERROR)) {
                throw new InvalidArgumentException('snapshot source and document differ');
            }
            $source = $wire;
        }
        $document = json_decode($source, false, 129, JSON_THROW_ON_ERROR);
        if (!$document instanceof \stdClass) {
            throw new InvalidArgumentException('snapshot must be a JSON object');
        }
        foreach (['flags', 'segments'] as $field) {
            if (property_exists($document, $field) && !$document->{$field} instanceof \stdClass) {
                throw new InvalidArgumentException("snapshot {$field} must be a JSON object");
            }
        }
        JsonDuplicateKeys::reject($source);
        $decoded = json_decode($source, true, 129, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !SnapshotValidator::withinJsonBudget($decoded)) {
            throw new InvalidArgumentException('snapshot exceeds JSON node or interoperability limits');
        }
        SnapshotShape::validate($decoded);
        $this->data = SnapshotNormalizer::normalize($decoded);
        SnapshotValidator::validate($this->data);
        // Associative decoding collapses {} and [] (and objects with numeric keys).
        // Keep JSON operands in their original shape for rule and segment matching.
        foreach ($this->data['segments'] ?? [] as $key => $segment) {
            $wireSegment = $document->segments->{$key};
            foreach (['included', 'excluded'] as $list) {
                if (isset($wireSegment->{$list}) && !is_array($wireSegment->{$list})) {
                    throw new InvalidArgumentException("segment {$list} must be a JSON array");
                }
            }
            if (isset($segment['conditions'])) {
                $this->data['segments'][$key]['conditions'] = self::withWireOperands(
                    $segment['conditions'], $wireSegment->conditions
                );
            }
        }
        $wireFlags = (array) $document->flags;
        foreach ($this->data['flags'] as $key => $flag) {
            $wireFlag = $wireFlags[$key];
            if (property_exists($wireFlag, 'metadata') && !$wireFlag->metadata instanceof \stdClass) {
                throw new InvalidArgumentException('flag metadata must be a JSON object');
            }
            if (!$wireFlag->variants instanceof \stdClass) {
                throw new InvalidArgumentException("flag {$key} variants must be a JSON object");
            }
            if (isset($wireFlag->prerequisites) && !is_array($wireFlag->prerequisites)) {
                throw new InvalidArgumentException('flag prerequisites must be a JSON array');
            }
            $wireRules = $wireFlag->rules ?? [];
            if (!is_array($wireRules)) {
                throw new InvalidArgumentException('flag rules must be a JSON array');
            }
            foreach ($flag['rules'] ?? [] as $i => $rule) {
                if (isset($wireRules[$i]->percentage) && !is_array($wireRules[$i]->percentage)) {
                    throw new InvalidArgumentException('rule percentage must be a JSON array');
                }
                if (array_key_exists('conditionGroups', $rule)) {
                    $wireGroups = $wireRules[$i]->conditionGroups;
                    if (!is_array($wireGroups)) {
                        throw new InvalidArgumentException('conditionGroups must be a JSON array');
                    }
                    foreach ($rule['conditionGroups'] as $groupIndex => $group) {
                        $this->data['flags'][$key]['rules'][$i]['conditionGroups'][$groupIndex] = self::withWireOperands(
                            $group, $wireGroups[$groupIndex], true
                        );
                    }
                }
                if (isset($rule['conditions'])) {
                    $this->data['flags'][$key]['rules'][$i]['conditions'] = self::withWireOperands(
                        $rule['conditions'], $wireRules[$i]->conditions
                    );
                }
            }
        }
        $this->document = $document;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @return array<int, array<string, mixed>>
     */
    private static function withWireOperands(array $conditions, mixed $wire, bool $grouped = false): array
    {
        if (!is_array($wire)) {
            throw new InvalidArgumentException('conditions must be a JSON array');
        }
        foreach ($conditions as $index => $condition) {
            $original = $wire[$index];
            if ($grouped && property_exists($original, 'values')
                    && (!is_array($original->values) || $original->values === [])) {
                throw new InvalidArgumentException('group condition values must be a non-empty array');
            }
            if (array_key_exists('value', $condition)) {
                $conditions[$index]['value'] = $original->value;
            }
            if (array_key_exists('values', $condition)) {
                if (!is_array($original->values)) {
                    throw new InvalidArgumentException('condition values must be a JSON array');
                }
                $conditions[$index]['values'] = $original->values;
            }
        }

        return $conditions;
    }

    public static function fromJson(string $payload): self
    {
        return new self($payload);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        // Callers may edit the returned conditions. Keep the verified document private.
        $data = $this->data;
        array_walk_recursive($data, static function (mixed &$value): void {
            if ($value instanceof \stdClass) {
                $value = json_decode(Jcs::wireJson($value), false, 129, JSON_THROW_ON_ERROR);
            }
        });

        return SnapshotNormalizer::withVariantObjects($data);
    }

    public function project(): string
    {
        return $this->data['project'];
    }

    public function environment(): string
    {
        return $this->data['environment'];
    }

    public function revision(): int
    {
        return $this->data['revision'];
    }

    public function etag(): string
    {
        return $this->data['etag'] ?? '';
    }

    public function generatedAt(): ?DateTimeImmutable
    {
        return isset($this->data['generatedAt']) ? new DateTimeImmutable($this->data['generatedAt']) : null;
    }

    /** @param array<string, string> $trustedKeys */
    public function verify(array $trustedKeys, bool $requireSignature): void
    {
        Integrity::verify($this->document, $trustedKeys, $requireSignature);
    }

    /**
     * @internal
     * @param array<string, string> $trustedKeys
     */
    public function verifyDeliveredIntegrity(array $trustedKeys, bool $requireSignature): void
    {
        $integrity = $this->document->integrity ?? null;
        if ($integrity === null && !$requireSignature) {
            throw new InvalidArgumentException('snapshot integrity is required');
        }
        if ($integrity instanceof \stdClass && ($integrity->signature ?? '') === ''
                && (property_exists($integrity, 'signature') || property_exists($integrity, 'keyId')
                    || property_exists($integrity, 'signatureAlgorithm'))) {
            throw new InvalidArgumentException('snapshot signature metadata requires a signature');
        }
        $this->verify($trustedKeys, $requireSignature);
    }

    /** @param array<string, mixed> $context */
    public function evaluate(string $flagKey, mixed $defaultValue, array $context = [], ?DateTimeImmutable $now = null): Resolution
    {
        return Evaluator::evaluate($this->data, $flagKey, $defaultValue, $context, $now);
    }

    public function annotateFallback(string $flagKey, Resolution $result): void
    {
        $flag = $this->data['flags'][$flagKey] ?? null;
        if ($result->errorCode !== '' && is_array($flag)) {
            $version = $flag['metadata']['gfeature.flag_version'] ?? null;
            if (is_string($version)) {
                $result->metadata['gfeature.flag_version'] = $version;
            }
            $matches = array_keys(array_filter($flag['variants'], static fn ($value) => Evaluator::jsonEqual($value, $result->value)));
            if (count($matches) === 1) {
                $result->metadata['gfeature.fallback_variant'] = (string) $matches[0];
            }
        }
    }

    /** @throws JsonException */
    public function toJson(): string
    {
        return Jcs::wireJson($this->document);
    }

    public function canonicalPayload(bool $withoutEtag = false): string
    {
        $document = clone $this->document;
        unset($document->integrity);
        if ($withoutEtag) {
            unset($document->etag);
        }

        return Jcs::encode($document);
    }
}
