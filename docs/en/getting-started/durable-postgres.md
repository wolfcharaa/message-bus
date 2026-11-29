---
doc_id: getting-started.durable-postgres
contract_revision: 3
---

# Durable PostgreSQL delivery

This path adds Command, durable Event, PostgreSQL storage, a PCNTL supervisor, and operator control to the same registry contract.

- Apply immutable SQL artifacts as a separate deploy step and run `schema:validate` before producers or workers start.

- A Command succeeds at `accepted` or `staged`; that does not mean its handler has completed.

- Workers use a dedicated runtime connection without a foreign transaction; children create process-local resources after fork.

- Prefer `PostgresRuntime::create()` for the package-owned wiring. It returns
  the bus, worker, backend, schema manager, delivery operations/maintenance,
  idempotency maintenance, and worker control built around one PDO and one
  registry. Put the static route next to the exact durable handler method;
  `RegistryCompiler` validates it and stores it in the artifact:

```php
enum AppWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
    case Email = 'email';
}

enum AppDeliveryPolicy: string implements DeliveryPolicyId
{
    case Standard = 'standard';
    case Email = 'email';
}

#[Handler(bindingId: 'command.send-welcome')]
#[Delivery(AppWorkerProfile::Email, AppDeliveryPolicy::Email)]
public function __invoke(SendWelcome $command): void
{
}
```

  `Delivery` has no mode string: Command requires it and is always durable;
  Query/Request reject it; Event without it is inline and Event with it is
  durable. `bindingId` is the stable recipient identity, while
  `AppWorkerProfile::Email` selects the queue and worker pool.

  Compose the exact enum cases once. One policy is selected per delivery;
  ordered middleware remains the composition mechanism for multiple behaviors:

```php
$profiles = new WorkerProfiles([
    new WorkerProfile(AppWorkerProfile::Default),
    new WorkerProfile(AppWorkerProfile::Email, parallelism: 4),
]);

$policies = new DeliveryPolicies([
    new DeliveryPolicy(AppDeliveryPolicy::Standard),
    new DeliveryPolicy(
        AppDeliveryPolicy::Email,
        maxAttempts: 5,
        retryDelaySeconds: 30,
    ),
]);

$runtime = PostgresRuntime::create(
    pdo: $processLocalPdo,
    registry: $registry,
    handlers: $handlerResolver,
    policies: $policies,
    profiles: $profiles,
    schema: 'application',
);

$receipt = $runtime->bus->dispatch($command);
$iteration = $runtime->worker->runOnce(
    $profiles->get(AppWorkerProfile::Email),
    $workerId,
);
```

  The host still creates and closes PDO, applies migrations as a deploy step,
  chooses policies/profiles, and creates a fresh runtime after each fork. Never
  pass an inherited parent PDO into `create()` in a child. The canonical
  registry, routes, and worker topology remain available as
  `$runtime->registry`, `$runtime->routes`, and `$runtime->profiles`; use the
  registry fingerprint for process/build correlation.

- Pass `routes: $explicitRoutes` only for a deliberate test or dynamic
  override. `PostgresRuntime::create()` validates either path against exact
  policy/profile enum cases, roles, and idempotency before constructing the
  backend. An unregistered profile fails with `MBC013`, before a producer can
  enqueue work for a nonexistent configured pool. Process liveness remains an
  operational heartbeat/status concern.

- Keep enum backed values stable and unique. The registry artifact stores enum
  class, case, and value; durable rows retain the profile value and a resolved
  policy snapshot. Renaming a class/case or changing its value is a deployment
  compatibility change and requires draining/migrating retained work and
  rebuilding the artifact.

- Run `composer example:durable` against disposable PostgreSQL; the in-memory backend is not persistence evidence.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
