<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Provider;

interface BuildProviderInterface
{
    public function getCapabilities(): BuildCapabilities;

    /** Submit using a stable, globally unique idempotency key. */
    public function queueBuild(BuildRequest $request): BuildResult;

    public function getStatus(string $externalId): BuildResult;

    public function cancelBuild(string $externalId): BuildResult;
}
