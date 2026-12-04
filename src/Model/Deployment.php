<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Model;

use SilverStripe\ORM\DataObject;

class Deployment extends DataObject
{
    private static string $table_name = 'StaticDeployment';
    private static array $db = [
        'Target' => 'Varchar(191)',
        'Provider' => 'Varchar(191)',
        'IdempotencyKey' => 'Varchar(64)',
        'ExternalID' => 'Varchar(255)',
        'Status' => 'Varchar(32)',
        'Message' => 'Text',
        'SubmittedAt' => 'Int',
        'LastCheckedAt' => 'Int',
    ];
    private static array $has_many = [
        'Requests' => DeploymentRequest::class,
    ];
    private static array $indexes = [
        'IdempotencyKey' => ['type' => 'unique', 'columns' => ['IdempotencyKey']],
    ];
    public function getTriggerDisplay(): string
    {
        $types = array_unique($this->Requests()->column('TriggerType'));
        $types = array_map(static fn ($type) => $type ?: 'Not recorded', $types);
        return count($types) > 1
            ? 'Multiple (' . $this->Requests()->count() . ' requests)'
            : ($types[0] ?? 'Not recorded');
    }

    public function getRequesterDisplay(): string
    {
        $names = [];
        foreach ($this->Requests() as $request) {
            $names[] = $request->getRequesterDisplay();
        }
        $names = array_values(array_unique($names));
        return count($names) > 1 ? 'Multiple' : ($names[0] ?? 'Not recorded');
    }

    private static string $default_sort = 'ID DESC';
}
