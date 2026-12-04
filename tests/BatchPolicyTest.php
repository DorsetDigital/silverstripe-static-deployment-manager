<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Tests;

use DorsetDigital\StaticDeployment\Service\BatchPolicy;
use PHPUnit\Framework\TestCase;

final class BatchPolicyTest extends TestCase
{
    public function testFixedWindowDoesNotSlide(): void
    {
        $policy = new BatchPolicy();
        $requests = [
            ['id' => 1, 'eligibleAt' => 100, 'scheduled' => false],
            ['id' => 2, 'eligibleAt' => 399, 'scheduled' => false],
        ];
        self::assertSame([], $policy->select($requests, 399));
        self::assertSame([1, 2], $policy->select($requests, 400));
    }

    public function testScheduledRequestFlushesOnlyEligibleRequests(): void
    {
        $requests = [
            ['id' => 1, 'eligibleAt' => 100, 'scheduled' => false],
            ['id' => 2, 'eligibleAt' => 110, 'scheduled' => true],
            ['id' => 3, 'eligibleAt' => 111, 'scheduled' => true],
        ];
        self::assertSame([], (new BatchPolicy())->select($requests, 109));
        self::assertSame([1, 2], (new BatchPolicy())->select($requests, 110));
        self::assertSame([1], (new BatchPolicy())->select($requests, 109, 300, true));
    }

    public function testZeroWindow(): void
    {
        self::assertSame([1], (new BatchPolicy())->select([
            ['id' => 1, 'eligibleAt' => 100, 'scheduled' => false],
        ], 100, 0));
    }
}
