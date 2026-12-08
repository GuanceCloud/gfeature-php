<?php

declare(strict_types=1);

namespace GFeature;

use OpenFeature\implementation\flags\EvaluationOptions;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\flags\EvaluationDetails;
use OpenFeature\interfaces\hooks\Hook;
use OpenFeature\interfaces\hooks\HookContext;
use OpenFeature\interfaces\hooks\HookHints;
use OpenFeature\interfaces\provider\ResolutionDetails;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextKeyInterface;
use Throwable;
use WeakMap;

/** @internal Per-invocation state, scoped to the current execution context. */
final class DecisionRead extends \OpenFeature\implementation\hooks\HookHints implements Hook
{
    /** @var ContextKeyInterface<self>|null */
    private static ?ContextKeyInterface $contextKey = null;
    /** @var WeakMap<ResolutionDetails, array{Telemetry, Resolution}> */
    private WeakMap $candidates;
    /** @var array{Telemetry, Resolution}|null */
    private ?array $selected = null;
    private ?Telemetry $first = null;
    public ?string $snapshotBranch = null;
    private ?ResolutionDetails $selectedDetails = null;
    private readonly int $started;
    private bool $resolving = false;

    public function __construct(private readonly string $key)
    {
        $this->candidates = new WeakMap();
        $this->started = hrtime(true);
    }

    public static function current(string $key): ?self
    {
        if (self::$contextKey === null) return null;
        $read = Context::getCurrent()->get(self::$contextKey);
        return $read instanceof self && $read->resolving && $read->key === $key ? $read : null;
    }

    /** @param callable(EvaluationOptions): EvaluationDetails $evaluate */
    public function evaluate(callable $evaluate, mixed $fallback): EvaluationDetails
    {
        self::$contextKey ??= Context::createKey('gfeature decision');
        $scope = Context::getCurrent()->with(self::$contextKey, $this)->activate();
        try {
            $details = $evaluate(new EvaluationOptions([$this], $this));
            $error = $details->getError();
            $owner = $this->selected[0] ?? ($error !== null ? $this->first : null);
            if ($owner !== null) {
                $raw = $this->selected[1] ?? null;
                $result = $error === null
                    ? new Resolution($details->getValue(), $details->getVariant(), $details->getReason() ?? '')
                    : Resolution::error($fallback, $error->getResolutionErrorCode()->getValue(), $error->getResolutionErrorMessage() ?? '');
                if ($raw !== null && $this->selectedDetails?->getError() === $error) {
                    $result->metadata = $raw->metadata;
                    $match = $raw->metadata['gfeature.fallback_variant'] ?? null;
                    if ($error !== null && is_string($match)) $this->snapshotBranch = $match;
                }
                $owner->evaluation($this->key, static fn () => $result, $fallback, $this->started);
            }
            return $details;
        } finally {
            $scope->detach();
        }
    }

    public function observe(Telemetry $telemetry): void { $this->first ??= $telemetry; }

    public function candidate(Telemetry $telemetry, ResolutionDetails $details, Resolution $raw): void
    {
        $this->observe($telemetry);
        $this->candidates[$details] = [$telemetry, $raw];
    }

    public function after(HookContext $context, ResolutionDetails $details, HookHints $hints): void
    {
        $this->resolving = false;
        $this->selected = $this->candidates[$details] ?? null;
        $this->selectedDetails = $details;
    }

    public function before(HookContext $context, HookHints $hints): ?EvaluationContext
    {
        $this->resolving = true;
        return null;
    }
    public function error(HookContext $context, Throwable $error, HookHints $hints): void { $this->resolving = false; }
    public function finally(HookContext $context, HookHints $hints): void {}
    public function supportsFlagValueType(string $flagValueType): bool { return true; }
}
