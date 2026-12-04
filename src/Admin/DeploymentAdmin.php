<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Admin;

use DorsetDigital\StaticDeployment\Model\Deployment;
use DorsetDigital\StaticDeployment\Model\DeploymentRequest;
use DorsetDigital\StaticDeployment\Service\DeploymentManager;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_Base;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use DorsetDigital\StaticDeployment\Admin\DeploymentRowActions;
use SilverStripe\Forms\DatetimeField;

class DeploymentAdmin extends LeftAndMain implements \SilverStripe\Security\PermissionProvider
{
    private static string $url_segment = 'deployments';
    private static string $menu_title = 'Deployments';
    private static string $menu_icon_class = 'font-icon-rocket';
    private static array $allowed_actions = ['EditForm', 'queueState'];

    public function providePermissions(): array
    {
        return [
            'STATIC_DEPLOYMENT_MANAGE' => 'Manage static deployments',
            'STATIC_DEPLOYMENT_IMMEDIATE' => 'Submit immediate static deployments',
        ];
    }

    private function canManage(): bool
    {
        return $this->canView() && (bool) \SilverStripe\Security\Permission::check('STATIC_DEPLOYMENT_MANAGE');
    }

    private function canBuildNow(): bool
    {
        return $this->canManage() && (bool) \SilverStripe\Security\Permission::check('STATIC_DEPLOYMENT_IMMEDIATE');
    }

    public function queueState(): HTTPResponse
    {
        if (!$this->canView()) {
            return $this->httpError(403);
        }
        $pending = DeploymentRequest::get()->filter('State', 'Pending');
        $active = Deployment::get()->filter('Status', ['Dispatching', 'Accepted', 'Queued', 'Running']);
        $queueHash = hash_init('sha256');
        foreach ($pending as $request) {
            hash_update($queueHash, json_encode([$request->ID, $request->EligibleAt, $request->SourceKey, $request->Target]));
        }
        $historyHash = hash_init('sha256');
        foreach (Deployment::get() as $deployment) {
            hash_update($historyHash, json_encode([$deployment->ID, $deployment->Status, $deployment->Message, $deployment->LastCheckedAt]));
        }
        $response = HTTPResponse::create(json_encode([
            'pending' => hash_final($queueHash),
            'history' => hash_final($historyHash),
            'active' => $pending->exists() || $active->exists(),
        ]));
        $response->addHeader('Content-Type', 'application/json');
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }

    public function getEditForm($id = null, $fields = null): Form
    {
        \SilverStripe\View\Requirements::javascript('dorsetdigital/silverstripe-static-deployment-manager:client/poll.js');
        $configured = (string) DeploymentManager::config()->get('provider') !== '';
        $pending = GridField::create(
            'PendingRequests',
            'Pending deployments',
            DeploymentRequest::get()->filter('State', 'Pending'),
            GridFieldConfig_Base::create()
        );
        $pending->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
            ->setDisplayFields([
                'Created' => 'Requested at',
                'BuildDue' => 'Build due',
                'TriggerDisplay' => 'Trigger',
                'RequesterDisplay' => 'Requested by',
            ]);
        $history = GridField::create(
            'DeploymentHistory',
            'Deployments',
            Deployment::get(),
            GridFieldConfig_Base::create()
        );
        $history->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
            ->setDisplayFields([
                'Created' => 'Submitted',
                'TriggerDisplay' => 'Trigger',
                'RequesterDisplay' => 'Requested by',
                'Status' => 'Status',
                'Message' => 'Message',
            ]);
        $history->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
            ->setFieldFormatting(['Status' => static function ($value) {
                $colour = match ($value) {
                    'Succeeded' => 'success',
                    'Failed' => 'danger',
                    'Queued', 'Unknown' => 'warning',
                    'Dispatching', 'Accepted', 'Running' => 'info',
                    default => 'secondary',
                };
                return '<span class="badge bg-' . $colour . ' ' . ($colour === 'success' || $colour === 'danger' ? 'text-white' : '') . '">' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '</span>';
            }]);
        $pending->getConfig()->removeComponentsByType(GridFieldFilterHeader::class);
        $history->getConfig()->removeComponentsByType(GridFieldFilterHeader::class);
        if ($configured && $this->canManage()) {
            $pending->getConfig()->addComponent(new DeploymentRowActions());
            $history->getConfig()->addComponent(new DeploymentRowActions());
        }
        $formFields = FieldList::create(
            LiteralField::create('PollingMarker', '<span class="deployment-poll-marker" data-url="' . htmlspecialchars($this->Link('queueState'), ENT_QUOTES, 'UTF-8') . '"></span>'),
            $pending,
            $history
        );
        $actions = FieldList::create();
        if ($configured && $this->canManage()) {
            $actions->push(FormAction::create('doDeploy', 'Deploy website')->addExtraClass('btn btn-primary'));
            $actions->push(FormAction::create('doSchedule', 'Schedule deployment')->addExtraClass('btn btn-info deployment-schedule'));
            if ($this->canBuildNow()) {
                $actions->push(FormAction::create('doBuildNow', 'Build now')->addExtraClass('btn btn-outline-secondary'));
            }
        } elseif (!$configured) {
            $formFields->insertBefore('PendingRequests', LiteralField::create(
                'MissingProvider', '<p class="alert alert-warning">No deployment provider configured.</p>'
            ));
        }
        if ($configured && $this->canManage()) {
            $formFields->push(HiddenField::create('RequestID'));
            $formFields->push(HiddenField::create('DeploymentID'));
            $formFields->push(HiddenField::create('ConfirmUnknown'));
            $formFields->push(HiddenField::create('ScheduledFor'));
            $actions->push(FormAction::create('doCancelRequest', 'Cancel pending request')->addExtraClass('d-none deployment-internal-action'));
            $actions->push(FormAction::create('doReschedule', 'Reschedule pending request')->addExtraClass('d-none deployment-internal-action'));
            $actions->push(FormAction::create('doCancelDeployment', 'Cancel remote deployment')->addExtraClass('d-none deployment-internal-action'));
            $actions->push(FormAction::create('doRetry', 'Retry deployment')->addExtraClass('d-none deployment-internal-action'));
        }
        $form = Form::create($this, 'EditForm', $formFields, $actions)->setHTMLID('Form_EditForm');
        $form->addExtraClass('cms-edit-form center fill-height');
        $form->setTemplate('DorsetDigital/StaticDeployment/Admin/DeploymentEditForm');
        $form->setAttribute('data-pjax-fragment', 'CurrentForm');
        return $form;
    }

    public function doDeploy(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, fn() => $this->manager()->deployManually(), 'Deployment queued.');
    }

    public function doSchedule(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, function () use ($data): void {
            if (empty($data['ScheduledFor'])) {
                throw new \InvalidArgumentException('Choose a future deployment time.');
            }
            $when = new \DateTimeImmutable($data['ScheduledFor']);
            if ($when->getTimestamp() <= time()) {
                throw new \InvalidArgumentException('Choose a future deployment time.');
            }
            $this->manager()->schedule($when, 'manual:' . bin2hex(random_bytes(16)), '', true);
        }, 'Deployment scheduled.');
    }

    public function doBuildNow(array $data, Form $form): HTTPResponse
    {
        if (!$this->canBuildNow()) {
            return $this->httpError(403);
        }
        return $this->perform($form, function (): void {
            if (!$this->manager()->buildNow()) {
                throw new \InvalidArgumentException('No deployment submitted; check the pending queue.');
            }
        }, 'Immediate deployment requested.');
    }

    public function doCancelRequest(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, function () use ($data): void {
            if (!$this->manager()->cancelRequest((int) ($data['RequestID'] ?? 0))) {
                throw new \InvalidArgumentException('Request is no longer pending.');
            }
        }, 'Pending request cancelled.');
    }

    public function doReschedule(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, function () use ($data): void {
            if (empty($data['ScheduledFor'])) {
                throw new \InvalidArgumentException('Choose a future deployment time.');
            }
            $when = new \DateTimeImmutable($data['ScheduledFor']);
            if ($when->getTimestamp() <= time() || !$this->manager()->reschedule((int) ($data['RequestID'] ?? 0), $when)) {
                throw new \InvalidArgumentException('Choose a future time and a pending scheduled request.');
            }
        }, 'Request rescheduled.');
    }

    public function doCancelDeployment(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, function () use ($data): void {
            if (!$this->manager()->cancelDeployment((int) ($data['DeploymentID'] ?? 0))) {
                throw new \InvalidArgumentException('Remote cancellation unavailable.');
            }
        }, 'Cancellation request processed.');
    }

    public function doRetry(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, function () use ($data): void {
            $this->manager()->retryDeployment((int) ($data['DeploymentID'] ?? 0), !empty($data['ConfirmUnknown']));
        }, 'Retry queued.');
    }

    private function manager(): DeploymentManager
    {
        return Injector::inst()->get(DeploymentManager::class);
    }

    private function perform(Form $form, callable $action, string $message): HTTPResponse
    {
        if (!$this->canManage()) {
            return $this->httpError(403);
        }
        try {
            $action();
            $form->sessionMessage($message, 'good');
        } catch (\InvalidArgumentException $e) {
            $form->sessionMessage($e->getMessage(), 'bad');
        } catch (\Throwable $e) {
            $form->sessionMessage('Deployment action failed. Check the deployment configuration and logs.', 'bad');
        }
        if ($this->getRequest()->isAjax()) {
            return $this->getResponseNegotiator()->respond($this->getRequest());
        }
        return $this->redirect($this->Link());
    }
}
