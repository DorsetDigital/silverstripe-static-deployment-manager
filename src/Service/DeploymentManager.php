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

    public function deploy(string $sourceKey = ''): DeploymentRequest
    {
        return $this->enqueue(time(), false, $sourceKey);
    }

    public function schedule(DateTimeInterface $when, string $sourceKey = ''): DeploymentRequest
    {
        return $this->enqueue($when->getTimestamp(), true, $sourceKey);
    }

    private function enqueue(int $when, bool $scheduled, string $sourceKey): DeploymentRequest
    {
        $provider = (string) self::config()->get('provider');
        $this->provider($provider);
        $request = DeploymentRequest::create([
            'Target' => self::config()->get('target'),
            'Provider' => $provider,
            'EligibleAt' => $when,
            'Scheduled' => $scheduled,
            'SourceKey' => $sourceKey,
            'RequestedByID' => Security::getCurrentUser()?->ID ?? 0,
        ]);
        $request->write();
        return $request;
    }

    public function cancelRequest(int $id): bool
    {
        DB::prepared_query(
            "UPDATE \"StaticDeploymentRequest\" SET \"State\" = 'Cancelled' WHERE \"ID\" = ? AND \"State\" = 'Pending'",
            [$id]
        );
        return DB::affected_rows() === 1;
    }

    public function reschedule(int $id, DateTimeInterface $when): bool
    {
        DB::prepared_query(
            "UPDATE \"StaticDeploymentRequest\" SET \"EligibleAt\" = ?, \"Scheduled\" = 1 WHERE \"ID\" = ? AND \"State\" = 'Pending'",
            [$when->getTimestamp(), $id]
        );
        return DB::affected_rows() === 1;
    }

    public function buildNow(): ?Deployment
    {
        $request = $this->deploy();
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

    private function dispatch(string $target, string $providerName, bool $force = false): ?Deployment
    {
        $provider = $this->provider($providerName);
        $now = time();
        $connection = DB::get_conn();
        // MySQL/MariaDB advisory lock serialises claims for this database.
        $lock = 'sdm:' . substr(hash('sha256', $connection->getSelectedDatabase()), 0, 59);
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
