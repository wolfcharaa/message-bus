---
doc_id: guides.custom-delivery-backend
contract_revision: 2
---

# Custom durable backend

Prefer `PostgresDeliveryBackend` unless an application has a concrete storage
or platform constraint that it cannot satisfy. `DurableDeliveryBackend` is a
complete delivery-state port, not an enqueue/dequeue abstraction; wrapping a
framework queue without equivalent fencing, history, recovery, and replay is
not compatible.

## Implement and own the adapter

Place the implementation, schema migrations, connection lifecycle, and
operational tooling in an infrastructure package owned by the application or
adapter vendor. The public port requires these observable groups:

| Methods | Required contract |
| --- | --- |
| `accept()` | Atomically persist the canonical message and delivery; reject conflicting message identity/content. |
| `claim()`, `heartbeat()`, `markHandlerStarted()` | Issue and validate an exact lease/fencing token; stale owners cannot extend or start work. |
| `succeed()`, `fail()` | Settle only the current fenced attempt once; a stale/duplicate settlement returns `false`. |
| `status()` | Return current delivery state plus retained failure/attempt identity without inventing missing history. |
| `cancel()` | Distinguish not-found, before-start terminal cancellation, running request, duplicate request, and already-terminal outcomes. |
| `recoverExpired()` | Process one bounded batch; retry a lost attempt only under its persisted safe policy, otherwise use `outcome_unknown`. |
| `replay()` | Create a new linked delivery from an eligible retained terminal failure; preserve replay/idempotency safety windows. |
| `prune()` | Plan or execute bounded deletion of terminal history only. |

Persist the policy snapshot with each delivery. Race outcomes and state/attempt
history must match the PostgreSQL adapter. Do not translate storage errors into
success, hide a lost lease, or allow mutable current configuration to rewrite
retained work.

## Register producer, worker, and operations paths

Use the same backend instance (or equivalent shared storage adapter) in both
durable acceptance and worker composition:

```php
$durable = new DurableRuntime($backend, $codecs, $policies, $profiles);
$bus = new DefaultMessageBus(
    registry: $registry,
    handlers: $handlers,
    routes: $routes,
    durable: $durable,
);
$worker = new DeliveryWorkerRuntime(
    backend: $backend,
    codecs: $codecs,
    registry: $registry,
    handlers: $handlers,
    dispatcher: $bus,
);
$deliveries = new DeliveryOperations($backend);
$maintenance = new DeliveryMaintenance($backend);
```

The host still owns connection creation/reset after fork, credentials, schema
deployment, worker topology, and recovery/pruning cadence. The package owns the
state protocol consumed through the port.

## Invoke and observe

Dispatch a durable Command and assert that its `CommandReceipt` is only an
acceptance result. Run or supervise the worker separately, then inspect
`status()` for the terminal outcome. Exercise cancellation while accepted and
running, a stale heartbeat/settlement, retry-budget exhaustion, lost-lease
recovery, replay, and dry-run retention. A happy enqueue/dequeue test is not
sufficient evidence.

## Verify conformance

Create a bootstrap returning a disposable backend, actor, draft factory, and
lease-expiry closure as documented in
[`resources/conformance/README.md`](../../../resources/conformance/README.md),
then run the packaged public-contract suite:

```bash
export MESSAGE_BUS_CONFORMANCE_BOOTSTRAP=/app/tests/message-bus/backend-conformance.php
php vendor/romanfedorskij/message-bus/resources/conformance/run-durable-backend.php
# {"schema":2,"accepted":"accepted","fenced_settlement":"passed","retry_budget":"passed","cancellation":"passed","lost_recovery":"passed","prune":"passed"}
```

Passing is necessary, not sufficient for production support. Adapter CI must
also cover concurrent claimers, process crash, connection loss, commit-ack
loss, clock/database semantics, migration from every supported schema, and
every supported storage version. Publish those guarantees explicitly.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
