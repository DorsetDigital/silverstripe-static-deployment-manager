<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Provider;

enum BuildStatus: string
{
    case Dispatching = 'Dispatching';
    case Accepted = 'Accepted';
    case Queued = 'Queued';
    case Running = 'Running';
    case Succeeded = 'Succeeded';
    case Failed = 'Failed';
    case Cancelled = 'Cancelled';
    case Unknown = 'Unknown';
    case Unsupported = 'Unsupported';
}
