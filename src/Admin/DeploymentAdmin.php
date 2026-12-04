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
use SilverStripe\Forms\HeaderField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\RequiredFields;

class DeploymentAdmin extends LeftAndMain
{
    private static string $url_segment = 'deployments';
    private static string $menu_title = 'Deployments';
    private static string $menu_icon_class = 'font-icon-rocket';
    private static array $allowed_actions = ['EditForm', 'queueState'];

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
        \\SilverStripe\\View\\Requirements::javascript('dorsetdigital/silverstripe-static-deployment-manager:client/poll.js');
        $configured = (string) DeploymentManager::config()->get('provider') !== '';
        $pending = GridField::create(
            'PendingRequests',
            'Pending deployments',
            DeploymentRequest::get()->filter('State', 'Pending'),
            GridFieldConfig_Base::create()
        );
        $pending->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
            ->setDisplayFields([
                'Created' => 'Requested',
                'EligibleAtDisplay' => 'Eligible at',
                'SourceKey' => 'Source',
                'Target' => 'Target',
            ]);
        $history = GridField::create(
            'DeploymentHistory',
            'Deployment history',
            Deployment::get(),
            GridFieldConfig_Base::create()
        );
        $history->getConfig()->getComponentByType(\SilverStripe\Forms\GridField\GridFieldDataColumns::class)
            ->setDisplayFields([
                'Created' => 'Submitted',
                'Target' => 'Target',
                'Status' => 'Status',
                'Message' => 'Message',
            ]);
        $formFields = FieldList::create(
            LiteralField::create('PollingMarker', '<span class="deployment-poll-marker" data-url="' . htmlspecialchars($this->Link('queueState'), ENT_QUOTES, 'UTF-8') . '"></span>'),
            HeaderField::create('DeploymentHeading', 'Deployments'),
            LiteralField::create('DeploymentHelp', '<p>Deploy queues a build. Build now submits eligible requests immediately; the provider controls execution.</p>'),
            DatetimeField::create('ScheduledFor', 'Schedule for'),
            $pending,
            $history
        );
        $actions = FieldList::create();
        if ($configured) {
            $actions->push(FormAction::create('doDeploy', 'Deploy')->addExtraClass('btn-primary'));
            $actions->push(FormAction::create('doSchedule', 'Schedule deployment'));
            $actions->push(FormAction::create('doBuildNow', 'Build now'));
        } else {
            $formFields->insertBefore('ScheduledFor', LiteralField::create(
                'MissingProvider', '<p class="alert alert-warning">No deployment provider configured.</p>'
            ));
        }
        $form = Form::create($this, 'EditForm', $formFields, $actions, RequiredFields::create());
        $form->addExtraClass('cms-edit-form center fill-height');
        $form->setTemplate('SilverStripe\\Admin\\LeftAndMain_EditForm');
        return $form;
    }

    public function doDeploy(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, fn() => $this->manager()->deploy(), 'Deployment queued.');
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
            $this->manager()->schedule($when, 'manual:' . bin2hex(random_bytes(16)));
        }, 'Deployment scheduled.');
    }

    public function doBuildNow(array $data, Form $form): HTTPResponse
    {
        return $this->perform($form, fn() => $this->manager()->buildNow(), 'Immediate deployment requested.');
    }

    private function manager(): DeploymentManager
    {
        return Injector::inst()->get(DeploymentManager::class);
    }

    private function perform(Form $form, callable $action, string $message): HTTPResponse
    {
        if (!$this->canView()) {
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
        return $this->redirect($this->Link());
    }
}
