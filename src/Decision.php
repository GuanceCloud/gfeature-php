<?php

declare(strict_types=1);

namespace GFeature;

use OpenFeature\implementation\flags\EvaluationOptions;
use OpenFeature\interfaces\flags\Client;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\flags\EvaluationDetails;

/** The result of a single client read and the corresponding application branch. */
final class Decision
{
    private function __construct(
        public readonly mixed $value,
        public readonly ?string $variant,
        public readonly ?string $reason,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?string $branchKey,
        public readonly string $branchSource,
    ) {
    }

    /** @param callable(EvaluationOptions): EvaluationDetails $evaluate */
    private static function read(string $key, mixed $fallback, ?string $branch, callable $evaluate): self
    {
        $read = new DecisionRead($key);
        $details = $read->evaluate($evaluate, $fallback);
        $error = $details->getError();
        if ($error === null) {
            $variant = $details->getVariant();
            return new self($details->getValue(), $variant, $details->getReason(), null, null, $variant, $variant === null ? 'none' : 'evaluation');
        }
        $source = 'caller';
        if ($branch === null || $branch === '') {
            $branch = $read->snapshotBranch;
            $source = $branch === null ? 'none' : 'snapshot';
        }
        return new self($fallback, null, 'ERROR', $error->getResolutionErrorCode()->getValue(),
            $error->getResolutionErrorMessage(), $branch, $source);
    }

    public static function getBooleanDecision(Client $client, string $flagKey, bool $defaultValue, ?EvaluationContext $context = null, ?string $branch = null): self
    {
        return self::read($flagKey, $defaultValue, $branch,
            static fn (EvaluationOptions $options) => $client->getBooleanDetails($flagKey, $defaultValue, $context, $options));
    }

    public static function getStringDecision(Client $client, string $flagKey, string $defaultValue, ?EvaluationContext $context = null, ?string $branch = null): self
    {
        return self::read($flagKey, $defaultValue, $branch,
            static fn (EvaluationOptions $options) => $client->getStringDetails($flagKey, $defaultValue, $context, $options));
    }

    public static function getIntegerDecision(Client $client, string $flagKey, int $defaultValue, ?EvaluationContext $context = null, ?string $branch = null): self
    {
        return self::read($flagKey, $defaultValue, $branch,
            static fn (EvaluationOptions $options) => $client->getIntegerDetails($flagKey, $defaultValue, $context, $options));
    }

    public static function getFloatDecision(Client $client, string $flagKey, float $defaultValue, ?EvaluationContext $context = null, ?string $branch = null): self
    {
        return self::read($flagKey, $defaultValue, $branch,
            static fn (EvaluationOptions $options) => $client->getFloatDetails($flagKey, $defaultValue, $context, $options));
    }

    /** @param array<array-key, mixed> $defaultValue */
    public static function getObjectDecision(Client $client, string $flagKey, array $defaultValue, ?EvaluationContext $context = null, ?string $branch = null): self
    {
        return self::read($flagKey, $defaultValue, $branch,
            static fn (EvaluationOptions $options) => $client->getObjectDetails($flagKey, $defaultValue, $context, $options));
    }
}
