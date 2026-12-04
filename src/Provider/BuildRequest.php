<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Provider;

final readonly class BuildRequest
{
    public function __construct(
        public string $idempotencyKey,
        public string $target,
    ) {}
}
