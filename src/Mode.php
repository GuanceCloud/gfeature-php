<?php

declare(strict_types=1);

namespace GFeature;

enum Mode: string
{
    case LOCAL_SNAPSHOT = 'local_snapshot';
    case REMOTE_OFREP = 'remote_ofrep';
}
