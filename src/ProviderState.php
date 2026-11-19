<?php

declare(strict_types=1);

namespace GFeature;

enum ProviderState: string
{
    case NOT_READY = 'NOT_READY';
    case READY = 'READY';
    case STALE = 'STALE';
    case STOPPING = 'STOPPING';
}
