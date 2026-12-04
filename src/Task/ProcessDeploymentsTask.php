<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Task;

use DorsetDigital\StaticDeployment\Service\DeploymentManager;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Input\InputInterface;

class ProcessDeploymentsTask extends BuildTask
{
    protected static string $commandName = 'process-deployments';
    protected string $title = 'Process static deployments';

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $manager = Injector::inst()->get(DeploymentManager::class);
        $manager->recoverInterruptedSubmissions();
        $manager->processQueue();
        $manager->refreshStatuses();
        $output->writeln('Deployment queue processed.');
        return 0;
    }
}
