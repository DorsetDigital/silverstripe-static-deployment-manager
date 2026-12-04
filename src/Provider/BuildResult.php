<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Provider;

final readonly class BuildResult
{
    public function __construct(
        public BuildStatus $status,
        public ?string $externalId = null,
        public string $message = '',
    ) {}
}
