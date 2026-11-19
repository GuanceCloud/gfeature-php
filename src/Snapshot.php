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
            $source = Jcs::wireJson($source);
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
        JsonDuplicateKeys::reject($source);
        $decoded = json_decode($source, true, 129, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !SnapshotValidator::withinJsonBudget($decoded)) {
            throw new InvalidArgumentException('snapshot exceeds JSON node or interoperability limits');
        }
        SnapshotShape::validate($decoded);
        $this->data = SnapshotNormalizer::normalize($decoded);
        SnapshotValidator::validate($this->data);
        $this->document = $document;
    }

    public static function fromJson(string $payload): self
    {
        return new self($payload);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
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

    /** @param array<string, mixed> $context */
    public function evaluate(string $flagKey, mixed $defaultValue, array $context = [], ?DateTimeImmutable $now = null): Resolution
    {
        return Evaluator::evaluate($this->data, $flagKey, $defaultValue, $context, $now);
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
