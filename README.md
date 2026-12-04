# Silverstripe Static Deployment Manager

Initial development foundation for Silverstripe 6 and PHP 8.3+.

No production provider is bundled. Provider packages implement BuildProviderInterface.
The provider owns remote queueing, execution and concurrency.

## Queue policy

Ordinary Deploy requests wait up to a configurable fixed consolidation window (default 300 seconds), plus processor cadence. Explicit scheduled requests become dispatchable at their requested time. Build now bypasses the window, not future eligibility. Group by target and provider before applying BatchPolicy. Never associate requests arriving after a dispatch claim with that build.

## Implementation status

This first increment contains the typed provider contract, pure batching policy and unit tests. Persistence, atomic claims, CMS actions, permission checks, CLI processing, status refresh and provider registration remain to be implemented. Do not install in production yet.

Provider results distinguish acceptance from success. Unsupported status/cancellation must be explicit. Transport uncertainty must not be retried blindly; a stable idempotency key is required.
