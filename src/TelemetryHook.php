<?php

declare(strict_types=1);

namespace GFeature;

use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\hooks\Hook;
use OpenFeature\interfaces\hooks\HookContext;
use OpenFeature\interfaces\hooks\HookHints;
use OpenFeature\interfaces\provider\ResolutionDetails;
use Throwable;

final class TelemetryHook implements Hook
{
    public function __construct(private readonly Telemetry $telemetry)
    {
    }

    public function before(HookContext $context, HookHints $hints): ?EvaluationContext
    {
        $this->telemetry->recordHook('before', $context->getFlagKey());

        return null;
    }

    public function after(HookContext $context, ResolutionDetails $details, HookHints $hints): void
    {
        $this->telemetry->recordHook('after', $context->getFlagKey());
    }

    public function error(HookContext $context, Throwable $error, HookHints $hints): void
    {
        $this->telemetry->recordHook('error', $context->getFlagKey(), $error);
    }

    public function finally(HookContext $context, HookHints $hints): void
    {
        if ($hints instanceof DecisionRead) $hints->observe($this->telemetry);
        $this->telemetry->recordHook('finally', $context->getFlagKey());
    }

    public function supportsFlagValueType(string $flagValueType): bool
    {
        return true;
    }
}
