<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Service;

use DateTimeInterface;
use DorsetDigital\StaticDeployment\Model\Deployment;
use DorsetDigital\StaticDeployment\Model\DeploymentRequest;
use DorsetDigital\StaticDeployment\Provider\BuildProviderInterface;
use DorsetDigital\StaticDeployment\Provider\BuildRequest;
use DorsetDigital\StaticDeployment\Provider\BuildStatus;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Security;

class DeploymentManager
{
    use Configurable;

    private static int $consolidation_window = 300;
    private static int $submission_timeout = 900;
    private static string $target = 'default';
    private static string $provider = '';

    private function provider(string $name): BuildProviderInterface
    {
        if ($name === '') {
            throw new \LogicException('No deployment provider configured');
        }
        $provider = Injector::inst()->get($name);
        if (!$provider instanceof BuildProviderInterface) {
            throw new \LogicException('Invalid deployment provider');
        }
        return $provider;
    }

    public function deploy(string $sourceDescription = ''): DeploymentRequest
    {
        return $this->enqueue(time(), false, '', 'Automatic', $sourceDescription);
    }

    public function schedule(DateTimeInterface $when, string $sourceKey, string $sourceDescription = '', bool $manual = false): DeploymentRequest
    {
        $this->validateSourceKey($sourceKey);
        $provider = (string) self::config()->get('provider');
        $this->provider($provider);
        return $this->withQueueLock(function () use ($when, $sourceKey, $provider, $sourceDescription, $manual): DeploymentRequest {
            $existing = $this->pendingSource($sourceKey, $provider)->first();
            if ($existing) {
                if ((int) $existing->EligibleAt !== $when->getTimestamp() || $existing->SourceDescription !== $sourceDescription) {
                    $existing->EligibleAt = $when->getTimestamp();
                    $existing->SourceDescription = $sourceDescription;
                    $existing->write();
                }
                return $existing;
            }
            return $this->enqueue($when->getTimestamp(), true, $sourceKey, $manual ? 'Scheduled' : 'Automatic', $sourceDescription);
        });
    }

    public function cancelBySource(string $sourceKey): bool
    {
        $this->validateSourceKey($sourceKey);
        return $this->withQueueLock(function () use ($sourceKey): bool {
            $cancelled = false;
            foreach ($this->pendingSource($sourceKey, (string) self::config()->get('provider')) as $request) {
                $cancelled = $this->cancelRequestUnlocked((int) $request->ID) || $cancelled;
            }
            return $cancelled;
        });
    }

    private function validateSourceKey(string $sourceKey): void
    {
        if (trim($sourceKey) === '' || strlen($sourceKey) > 191 || trim($sourceKey) !== $sourceKey) {
            throw new \InvalidArgumentException('Source key must be non-empty, trimmed and at most 191 bytes');
        }
    }

    private function pendingSource(string $sourceKey, string $provider): \SilverStripe\ORM\DataList
    {
        return DeploymentRequest::get()->filter([
            'Target' => self::config()->get('target'),
            'Provider' => $provider,
            'SourceKey' => $sourceKey,
            'Scheduled' => true,
            'State' => 'Pending',
        ]);
    }

    private function withQueueLock(callable $callback): mixed
    {
        $lock = $this->queueLockName();
        if ((int) DB::prepared_query('SELECT GET_LOCK(?, 10)', [$lock])->value() !== 1) {
            throw new \RuntimeException('Could not acquire deployment queue lock');
        }
        try {
            return $callback();
        } finally {
            DB::prepared_query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function queueLockName(): string
    {
        return 'sdm:' . substr(hash('sha256', (string) DB::get_conn()->getSelectedDatabase()), 0, 59);
    }

    public function deployManually(): DeploymentRequest
    {
        return $this->enqueue(time(), false, '', 'Manual');
    }

    private function enqueue(int $when, bool $scheduled, string $sourceKey, string $trigger, string $sourceDescription = ''): DeploymentRequest
    {
        $provider = (string) self::config()->get('provider');
        $this->provider($provider);
        $request = DeploymentRequest::create([
            'Target' => self::config()->get('target'),
            'Provider' => $provider,
            'EligibleAt' => $when,
            'Scheduled' => $scheduled,
            'SourceKey' => $sourceKey,
            'TriggerType' => $trigger,
            'SourceDescription' => $sourceDescription,
            'RequesterName' => Security::getCurrentUser()?->getName() ?? 'System',
            'RequestedByID' => Security::getCurrentUser()?->ID ?? 0,
        ]);
        $request->write();
        return $request;
    }

    public function cancelRequest(int $id): bool
    {
        return $this->withQueueLock(fn(): bool => $this->cancelRequestUnlocked($id));
    }

    private function cancelRequestUnlocked(int $id): bool
    {
        DB::prepared_query(
            "UPDATE \"StaticDeploymentRequest\" SET \"State\" = 'Cancelled' WHERE \"ID\" = ? AND \"State\" = 'Pending'",
            [$id]
        );
        return DB::affected_rows() === 1;
    }

    public function reschedule(int $id, DateTimeInterface $when): bool
    {
        return $this->withQueueLock(fn(): bool => $this->rescheduleUnlocked($id, $when));
    }

    private function rescheduleUnlocked(int $id, DateTimeInterface $when): bool
    {
        DB::prepared_query(
            "UPDATE \"StaticDeploymentRequest\" SET \"EligibleAt\" = ?, \"Scheduled\" = 1 WHERE \"ID\" = ? AND \"State\" = 'Pending' AND \"Scheduled\" = 1",
            [$when->getTimestamp(), $id]
        );
        return DB::affected_rows() === 1;
    }

    public function retryDeployment(int $id, bool $confirmUnknown = false): DeploymentRequest
    {
        return $this->withQueueLock(function () use ($id, $confirmUnknown): DeploymentRequest {
            $original = Deployment::get()->byID($id);
            if (!$original || !in_array($original->Status, ['Failed', 'Cancelled', 'Unknown'], true)) {
                throw new \LogicException('Deployment is not eligible for retry');
            }
            if ($original->Status === 'Unknown' && !$confirmUnknown) {
                throw new \LogicException('Retry requires confirmation of possible duplicate build');
            }
            $this->provider($original->Provider);
            $pending = DeploymentRequest::get()->filter([
                'RetryOfID' => $id, 'State' => 'Pending',
            ])->first();
            if ($pending) {
                return $pending;
            }
            $request = DeploymentRequest::create([
                'Target' => $original->Target,
                'Provider' => $original->Provider,
                'EligibleAt' => time(),
                'Scheduled' => false,
                'RetryOfID' => $id,
                'TriggerType' => 'Retry',
                'RequesterName' => Security::getCurrentUser()?->getName() ?? 'System',
                'RequestedByID' => Security::getCurrentUser()?->ID ?? 0,
            ]);
            $request->write();
            return $request;
        });
    }

    public function buildNow(): ?Deployment
    {
        $request = $this->enqueue(time(), false, '', 'Immediate');
        return $this->dispatch($request->Target, $request->Provider, true);
    }

    public function processQueue(): void
    {
        $groups = [];
        foreach (DeploymentRequest::get()->filter(['State' => 'Pending', 'EligibleAt:LessThanOrEqual' => time()]) as $request) {
            $groups[$request->Provider][$request->Target] = true;
        }
        foreach ($groups as $provider => $targets) {
            foreach (array_keys($targets) as $target) {
                $this->dispatch((string) $target, (string) $provider);
            }
        }
    }

    /**
     * Interrupted submissions are ambiguous: do not submit again.
     * The timeout must exceed the provider's maximum HTTP timeout.
     */
    public function recoverInterruptedSubmissions(): void
    {
        DB::prepared_query(
            "UPDATE \"StaticDeployment\" SET \"Status\" = ?, \"Message\" = ? WHERE \"Status\" = ? AND \"SubmittedAt\" <= ?",
            [BuildStatus::Unknown->value, 'Submission interrupted; check the build provider.',
                BuildStatus::Dispatching->value, time() - max(1, (int) self::config()->get('submission_timeout'))]
        );
    }

    public function refreshStatuses(): void
    {
        foreach (Deployment::get()->filter([
            'Status' => ['Accepted', 'Queued', 'Running', 'Unknown'],
            'ExternalID:not' => '',
        ]) as $deployment) {
            try {
                $this->refreshStatus((int) $deployment->ID);
            } catch (\Throwable $e) {
                // A failing provider must not prevent other deployments being checked.
                \SilverStripe\Core\Injector\Injector::inst()->get(\Psr\Log\LoggerInterface::class)
                    ->warning('Deployment status refresh failed', ['deployment' => $deployment->ID]);
            }
        }
    }

    public function refreshStatus(int $id): bool
    {
        return $this->remoteOperation($id, false);
    }

    public function cancelDeployment(int $id): bool
    {
        return $this->remoteOperation($id, true);
    }

    private function remoteOperation(int $id, bool $cancel): bool
    {
        // Serialise remote operations per deployment, not across the queue.
        $lock = 'sdr:' . substr(hash('sha256', $this->queueLockName() . ':' . $id), 0, 59);
        if ((int) DB::prepared_query('SELECT GET_LOCK(?, 0)', [$lock])->value() !== 1) {
            return false;
        }
        try {
            $deployment = Deployment::get()->byID($id);
            if (!$deployment || !$deployment->ExternalID ||
                !in_array($deployment->Status, ['Accepted', 'Queued', 'Running', 'Unknown'], true)) {
                return false;
            }
            $provider = $this->provider($deployment->Provider);
            $capabilities = $provider->getCapabilities();
            if ($cancel ? !$capabilities->cancellation : !$capabilities->statusUpdates) {
                return false;
            }
            $result = $cancel
                ? $provider->cancelBuild($deployment->ExternalID)
                : $provider->getStatus($deployment->ExternalID);
            if ($result->status === BuildStatus::Unsupported || $result->status === BuildStatus::Dispatching) {
                return false;
            }
            $deployment->Status = $result->status->value;
            $deployment->Message = $result->message;
            $deployment->LastCheckedAt = time();
            $deployment->write();
            return true;
        } finally {
            DB::prepared_query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function dispatch(string $target, string $providerName, bool $force = false): ?Deployment
    {
        $provider = $this->provider($providerName);
        $now = time();
        $connection = DB::get_conn();
        // MySQL/MariaDB advisory lock serialises claims for this database.
        $lock = $this->queueLockName();
        if ((int) DB::prepared_query('SELECT GET_LOCK(?, 10)', [$lock])->value() !== 1) {
            return null;
        }
        try {
            $connection->transactionStart();
            try {
                $rows = [];
                foreach (DeploymentRequest::get()->filter([
                    'Target' => $target, 'Provider' => $providerName,
                    'State' => 'Pending', 'EligibleAt:LessThanOrEqual' => $now,
                ]) as $request) {
                    $rows[] = ['id' => (int) $request->ID, 'eligibleAt' => (int) $request->EligibleAt,
                        'scheduled' => (bool) $request->Scheduled];
                }
                $ids = (new BatchPolicy())->select($rows, $now, (int) self::config()->get('consolidation_window'), $force);
                if (!$ids) {
                    $connection->transactionEnd();
                    return null;
                }
                $deployment = Deployment::create([
                    'Target' => $target, 'Provider' => $providerName,
                    'IdempotencyKey' => bin2hex(random_bytes(32)),
                    'Status' => BuildStatus::Dispatching->value, 'SubmittedAt' => $now,
                ]);
                $deployment->write();
                $claimed = 0;
                foreach ($ids as $id) {
                    DB::prepared_query(
                        "UPDATE \"StaticDeploymentRequest\" SET \"State\" = 'Claimed', \"DeploymentID\" = ? WHERE \"ID\" = ? AND \"State\" = 'Pending' AND \"EligibleAt\" <= ?",
                        [$deployment->ID, $id, $now]
                    );
                    $claimed += DB::affected_rows();
                }
                if (!$claimed) {
                    $connection->transactionRollback();
                    return null;
                }
                $connection->transactionEnd();
            } catch (\Throwable $e) {
                $connection->transactionRollback();
                throw $e;
            }
        } finally {
            DB::prepared_query('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        // No database transaction or lock is held during network I/O.
        try {
            $result = $provider->queueBuild(new BuildRequest($deployment->IdempotencyKey, $target));
            $deployment->Status = $result->status->value;
            $deployment->ExternalID = $result->externalId ?? '';
            $deployment->Message = $result->message;
        } catch (\Throwable $e) {
            // Submission may have succeeded remotely. Never blindly retry.
            $deployment->Status = BuildStatus::Unknown->value;
            $deployment->Message = 'Submission outcome uncertain; check the build provider.';
        }
        $deployment->write();
        return $deployment;
    }
}
