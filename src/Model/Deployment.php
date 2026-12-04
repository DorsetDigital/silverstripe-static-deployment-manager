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
    private static string $default_sort = 'ID DESC';
}
