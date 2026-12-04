# Silverstripe Static Deployment Manager

Initial development foundation for Silverstripe 6 and PHP 8.3+.

No production provider is bundled. Provider packages implement BuildProviderInterface.
The provider owns remote queueing, execution and concurrency.

## Queue policy

Ordinary Deploy requests wait up to a configurable fixed consolidation window (default 300 seconds), plus processor cadence. Explicit scheduled requests become dispatchable at their requested time. Build now bypasses the window, not future eligibility. Group by target and provider before applying BatchPolicy. Never associate requests arriving after a dispatch claim with that build.

## Implementation status

This first increment contains the typed provider contract, pure batching policy and unit tests. Persistence, atomic claims, CMS actions, permission checks, CLI processing, status refresh and provider registration remain to be implemented. Do not install in production yet.

Provider results distinguish acceptance from success. Unsupported status/cancellation must be explicit. Transport uncertainty must not be retried blindly; a stable idempotency key is required.


## Development installation

```sh
composer require dorsetdigital/silverstripe-static-deployment-manager:dev-feature/initial-module
```

Run the normal Silverstripe database build and flush after installation.

The CMS section is available at `/admin/deployments/`. Without a configured provider,
the section displays a warning and cannot submit builds.

Configure a provider implementing BuildProviderInterface using its Injector service name:

```yaml
DorsetDigital\StaticDeployment\Service\DeploymentManager:
  provider: 'YourProviderService'
  target: 'default'
  consolidation_window: 300
  submission_timeout: 900
```

Run `vendor/bin/sake tasks:process-deployments` every minute to process the queue and
refresh provider statuses.

CMS permissions: STATIC_DEPLOYMENT_MANAGE and STATIC_DEPLOYMENT_IMMEDIATE, in
addition to access to the Deployments section.
