---
doc_id: operations.worker-profiles
contract_revision: 2
---

# Worker profiles

One immutable profile is the single public identity of one durable queue and
its worker pool. The application declares the closed set with a string-backed
enum instead of repeating profile and lane strings:

```php
enum AppWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
    case Email = 'email';
}

$profiles = new WorkerProfiles([
    new WorkerProfile(AppWorkerProfile::Default),
    new WorkerProfile(AppWorkerProfile::Email, parallelism: 4),
]);

$supervisor->run($profiles->get(AppWorkerProfile::Email));
```

Every process started with `AppWorkerProfile::Email` competes for the same
logical queue. Start more processes or raise `parallelism` to scale that pool;
declare another enum case to isolate work. Arbitrary handler filters are not a
routing contract.

- `RuntimeConfigurationRule`/`PostgresRuntime::create()` reject a durable route
  whose exact enum case is absent from `WorkerProfiles` (`MBC013`). This proves
  the configured topology, not that an OS process is currently alive; use
  worker heartbeat/status and backlog monitoring for liveness.

- Backed values must be non-empty and unique across the topology. They are the
  durable queue discriminator, so changing one requires a coordinated retained
  work migration and registry rebuild.

- Heartbeat interval must be materially shorter than the lease and fit the storage-outage budget.

- The child runtime factory creates fresh process-local connections after fork.

- External Docker/systemd grace must exceed the internal drain and kill window.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
