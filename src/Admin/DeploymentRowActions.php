<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Admin;

use DorsetDigital\StaticDeployment\Model\DeploymentRequest;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\AbstractGridFieldComponent;
use SilverStripe\Forms\GridField\GridField_ColumnProvider;

class DeploymentRowActions extends AbstractGridFieldComponent implements GridField_ColumnProvider
{
    public function augmentColumns($gridField, &$columns)
    {
        $columns[] = 'DeploymentActions';
    }

    public function getColumnsHandled($gridField)
    {
        return ['DeploymentActions'];
    }

    public function getColumnMetadata($gridField, $columnName)
    {
        return ['title' => 'Actions'];
    }

    public function getColumnAttributes($gridField, $record, $columnName)
    {
        return ['class' => 'grid-field__col-compact'];
    }

    public function getColumnContent($gridField, $record, $columnName)
    {
        $actions = [];
        if ($record instanceof DeploymentRequest) {
            if ($record->State === 'Pending') {
                $actions['doCancelRequest'] = 'Cancel';
                if ($record->Scheduled) {
                    $actions['doReschedule'] = 'Reschedule';
                }
            }
        } else {
            if (in_array($record->Status, ['Failed', 'Cancelled', 'Unknown'], true)) {
                $actions['doRetry'] = 'Retry';
            }
            if ($record->ExternalID && in_array($record->Status, ['Accepted', 'Queued', 'Running', 'Unknown'], true)) {
                try {
                    $provider = Injector::inst()->get($record->Provider);
                    if ($provider->getCapabilities()->cancellation) {
                        $actions['doCancelDeployment'] = 'Cancel';
                    }
                } catch (\Throwable $e) {
                    // An unavailable provider cannot cancel a deployment.
                }
            }
        }
        $html = '';
        foreach ($actions as $action => $label) {
            $html .= sprintf(
                '<button type="button" class="btn btn-secondary btn-sm deployment-row-action" data-action="%s" data-record="%d" data-unknown="%d">%s</button> ',
                $action,
                $record->ID,
                $record->Status === 'Unknown' ? 1 : 0,
                $label
            );
        }
        return $html;
    }
}
