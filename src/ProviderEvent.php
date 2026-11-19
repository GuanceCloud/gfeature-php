<?php

declare(strict_types=1);

namespace GFeature;

final class ProviderEvent
{
    public const READY = 'PROVIDER_READY';
    public const ERROR = 'PROVIDER_ERROR';
    public const STALE = 'PROVIDER_STALE';
    public const CONFIGURATION_CHANGED = 'PROVIDER_CONFIGURATION_CHANGED';
}
