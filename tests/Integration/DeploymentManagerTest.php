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

    public function testStatusRefreshAndCancellation(): void
    {
        $manager = new DeploymentManager();
        $first = $manager->buildNow();
        self::assertNotNull($first);
        self::assertTrue($manager->refreshStatus((int) $first->ID));
        self::assertSame('Succeeded', Deployment::get()->byID($first->ID)->Status);
        self::assertFalse($manager->cancelDeployment((int) $first->ID));

        $second = $manager->buildNow();
        self::assertNotNull($second);
        self::assertTrue($manager->cancelDeployment((int) $second->ID));
        self::assertSame('Cancelled', Deployment::get()->byID($second->ID)->Status);
        self::assertFalse($manager->refreshStatus((int) $second->ID));
    }

    public function testUnsupportedCapabilities(): void
    {
        $provider = new TestBuildProvider();
        $provider->supportsOperations = false;
        Injector::inst()->registerService($provider, TestBuildProvider::class);
        $manager = new DeploymentManager();
        $deployment = $manager->buildNow();
        self::assertNotNull($deployment);
        self::assertFalse($manager->refreshStatus((int) $deployment->ID));
        self::assertFalse($manager->cancelDeployment((int) $deployment->ID));
        self::assertSame('Accepted', Deployment::get()->byID($deployment->ID)->Status);
        self::assertSame(0, $provider->remoteOperations);
    }

    public function testInterruptedSubmissionRecovery(): void
    {
        DeploymentManager::config()->set('submission_timeout', 900);
        $old = Deployment::create([
            'Status' => 'Dispatching',
            'SubmittedAt' => time() - 1000,
            'IdempotencyKey' => bin2hex(random_bytes(32)),
        ]);
        $old->write();
        $recent = Deployment::create([
            'Status' => 'Dispatching',
            'SubmittedAt' => time(),
            'IdempotencyKey' => bin2hex(random_bytes(32)),
        ]);
        $recent->write();
        (new DeploymentManager())->recoverInterruptedSubmissions();
        self::assertSame('Unknown', Deployment::get()->byID($old->ID)->Status);
        self::assertSame('Dispatching', Deployment::get()->byID($recent->ID)->Status);
        self::assertSame(2, Deployment::get()->count());
    }

    public function testConsolidationAndFutureRequests(): void
    {
        $manager = new DeploymentManager();
        DeploymentManager::config()->set('consolidation_window', 300);
        $first = $manager->deploy();
        $second = $manager->deploy();
        $future = $manager->schedule(new DateTimeImmutable('+1 hour'), 'blogpost:456');
        $manager->processQueue();
        self::assertSame(0, Deployment::get()->count());

        $due = $manager->schedule(new DateTimeImmutable('-1 minute'), 'blogpost:123');
        $manager->processQueue();
        self::assertSame(1, Deployment::get()->count());
        foreach ([$first, $second, $due] as $request) {
            self::assertSame('Claimed', DeploymentRequest::get()->byID($request->ID)->State);
        }
        self::assertSame('Pending', DeploymentRequest::get()->byID($future->ID)->State);
        $manager->processQueue();
        self::assertSame(1, Deployment::get()->count());
    }

    public function testBuildNowLeavesFutureRequestsUntouched(): void
    {
        DeploymentManager::config()->set('consolidation_window', 300);
        $manager = new DeploymentManager();
        $pending = $manager->deploy();
        $future = $manager->schedule(new DateTimeImmutable('+1 hour'), 'blogpost:123');
        $deployment = $manager->buildNow();
        self::assertNotNull($deployment);
        self::assertSame((int) $deployment->ID, (int) DeploymentRequest::get()->byID($pending->ID)->DeploymentID);
        self::assertSame('Pending', DeploymentRequest::get()->byID($future->ID)->State);
        self::assertSame(1, Deployment::get()->count());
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
    public bool $supportsOperations = true;
    public int $remoteOperations = 0;

    public function getCapabilities(): BuildCapabilities
    {
        return new BuildCapabilities($this->supportsOperations, $this->supportsOperations);
    }

    public function queueBuild(BuildRequest $request): BuildResult
    {
        return new BuildResult(BuildStatus::Accepted, 'test-build');
    }

    public function getStatus(string $externalId): BuildResult
    {
        $this->remoteOperations++;
        return new BuildResult(BuildStatus::Succeeded, $externalId);
    }

    public function cancelBuild(string $externalId): BuildResult
    {
        $this->remoteOperations++;
        return new BuildResult(BuildStatus::Cancelled, $externalId);
    }
}
