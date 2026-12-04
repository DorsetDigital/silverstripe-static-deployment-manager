<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Tests\Integration;

use DateTimeImmutable;
use DorsetDigital\StaticDeployment\Model\Deployment;
use DorsetDigital\StaticDeployment\Model\DeploymentRequest;
use DorsetDigital\StaticDeployment\Provider\BuildCapabilities;
use DorsetDigital\StaticDeployment\Provider\BuildProviderInterface;
use DorsetDigital\StaticDeployment\Provider\BuildRequest;
use DorsetDigital\StaticDeployment\Provider\BuildResult;
use DorsetDigital\StaticDeployment\Provider\BuildStatus;
use DorsetDigital\StaticDeployment\Service\DeploymentManager;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

class DeploymentManagerTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Injector::inst()->registerService(new TestBuildProvider(), TestBuildProvider::class);
        DeploymentManager::config()->set('provider', TestBuildProvider::class);
        DeploymentManager::config()->set('consolidation_window', 0);
    }

    public function testScheduleReplacesPendingRequest(): void
    {
        $manager = new DeploymentManager();
        $first = $manager->schedule(new DateTimeImmutable('+1 hour'), 'blogpost:123');
        $when = new DateTimeImmutable('+2 hours');
        $second = $manager->schedule($when, 'blogpost:123');
        self::assertSame((int) $first->ID, (int) $second->ID);
        self::assertSame($when->getTimestamp(), (int) $second->EligibleAt);
        self::assertTrue($manager->cancelBySource('blogpost:123'));
        self::assertFalse($manager->cancelBySource('blogpost:123'));
        $third = $manager->schedule($when, 'blogpost:123');
        self::assertNotSame((int) $first->ID, (int) $third->ID);
    }

    public function testRetryPreservesOriginalAndDeduplicatesPendingRequests(): void
    {
        $manager = new DeploymentManager();
        $original = Deployment::create([
            'Target' => 'default',
            'Provider' => TestBuildProvider::class,
            'Status' => BuildStatus::Failed->value,
            'IdempotencyKey' => bin2hex(random_bytes(32)),
        ]);
        $original->write();
        $first = $manager->retryDeployment((int) $original->ID);
        $second = $manager->retryDeployment((int) $original->ID);
        self::assertSame((int) $first->ID, (int) $second->ID);
        self::assertSame((int) $original->ID, (int) $first->RetryOfID);
        $manager->processQueue();
        $request = DeploymentRequest::get()->byID($first->ID);
        self::assertSame('Claimed', $request->State);
        self::assertSame('Failed', Deployment::get()->byID($original->ID)->Status);
        self::assertSame('Accepted', $request->Deployment()->Status);
    }

    public function testUnknownRetryRequiresConfirmation(): void
    {
        $original = Deployment::create([
            'Target' => 'default',
            'Provider' => TestBuildProvider::class,
            'Status' => BuildStatus::Unknown->value,
            'IdempotencyKey' => bin2hex(random_bytes(32)),
        ]);
        $original->write();
        $this->expectException(\LogicException::class);
        (new DeploymentManager())->retryDeployment((int) $original->ID);
    }
}

class TestBuildProvider implements BuildProviderInterface
{
    public function getCapabilities(): BuildCapabilities
    {
        return new BuildCapabilities(true, true);
    }

    public function queueBuild(BuildRequest $request): BuildResult
    {
        return new BuildResult(BuildStatus::Accepted, 'test-build');
    }

    public function getStatus(string $externalId): BuildResult
    {
        return new BuildResult(BuildStatus::Succeeded, $externalId);
    }

    public function cancelBuild(string $externalId): BuildResult
    {
        return new BuildResult(BuildStatus::Cancelled, $externalId);
    }
}
