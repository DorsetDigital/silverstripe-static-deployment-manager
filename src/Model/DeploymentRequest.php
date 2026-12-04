<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Model;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

class DeploymentRequest extends DataObject
{
    private static string $table_name = 'StaticDeploymentRequest';
    private static array $db = [
        'Target' => 'Varchar(191)',
        'Provider' => 'Varchar(191)',
        'EligibleAt' => 'Int',
        'Scheduled' => 'Boolean',
        'SourceKey' => 'Varchar(191)',
        'TriggerType' => 'Varchar(32)',
        'SourceDescription' => 'Varchar(255)',
        'RequesterName' => 'Varchar(255)',
        'State' => "Enum('Pending,Claimed,Cancelled','Pending')",
    ];
    private static array $has_one = [
        'Deployment' => Deployment::class,
        'RetryOf' => Deployment::class,
        'RequestedBy' => Member::class,
    ];
    private static array $indexes = [
        'QueueLookup' => ['columns' => ['State', 'EligibleAt']],
    ];
    public function getEligibleAtDisplay(): string
    {
        return date('Y-m-d H:i:s T', (int) $this->EligibleAt);
    }

    public function getBuildDue(): string
    {
        $due = (int) $this->EligibleAt;
        if (!$this->Scheduled) {
            $window = (int) \DorsetDigital\StaticDeployment\Service\DeploymentManager::config()->get('consolidation_window');
            $group = self::get()->filter([
                'State' => 'Pending',
                'Target' => $this->Target,
                'Provider' => $this->Provider,
            ]);
            $ordinary = $group->filter('Scheduled', false)->sort('EligibleAt', 'ASC')->first();
            $scheduled = $group->filter('Scheduled', true)->sort('EligibleAt', 'ASC')->first();
            $due = (int) ($ordinary ? $ordinary->EligibleAt : $this->EligibleAt) + $window;
            if ($scheduled) {
                $due = min($due, (int) $scheduled->EligibleAt);
            }
            $due = max((int) $this->EligibleAt, $due);
        }
        return date('Y-m-d H:i:s T', $due);
    }

    public function getTriggerDisplay(): string
    {
        return $this->TriggerType ?: 'Not recorded';
    }

    public function getRequesterDisplay(): string
    {
        return $this->RequesterName ?: ($this->RequestedByID ? ($this->RequestedBy()->getName() ?: 'Deleted user') : 'Not recorded');
    }

    private static string $default_sort = 'EligibleAt ASC, ID ASC';
}
