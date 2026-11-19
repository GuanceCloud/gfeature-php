<?php

declare(strict_types=1);

namespace GFeature;

enum SnapshotSource: string
{
    case NONE = '';
    case INITIAL = 'initial';
    case CACHE = 'cache';
    case ENDPOINT = 'endpoint';
}
