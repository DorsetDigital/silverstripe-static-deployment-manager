<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Provider;

final readonly class BuildCapabilities
{
    public function __construct(
        public bool $statusUpdates = false,
        public bool $cancellation = false,
    ) {}
}
