---
doc_id: guides.runtime-observer
contract_revision: 5
---

# Runtime observer

Use `PsrLogRuntimeObserver` when structured PSR-3 logs are sufficient. Implement
`RuntimeObserver` only for another metrics/trace/event adapter. Portable events
are typed and redacted; they intentionally never contain payloads, credentials,
raw exception messages, or traces.

Use the separate `RuntimeFailureSink` only when a process-local trusted logger
must receive the original `Throwable`. It is not a portable event stream.
`ObserverFailureSink` is the final emergency channel for failures in either
adapter.

## Implement and place an observer

Keep the adapter in application infrastructure. Consume the normalized typed
fields and never reconstruct business payloads:

```php
use Wolfcharaa\MessageBus\Observability\RuntimeEvent;
use Wolfcharaa\MessageBus\Observability\RuntimeObserver;

final readonly class MetricsObserver implements RuntimeObserver
{
    public function __construct(private Metrics $metrics) {}

    public function observe(RuntimeEvent $event): void
    {
        $this->metrics->increment(
            'message_bus_' . $event->type->value,
            ['severity' => $event->severity()->value],
        );
    }
}
```

Observer work runs synchronously on the dispatch/worker path, so keep it
bounded and non-blocking. The runtime wraps it in a best-effort boundary: an
observer exception is sent to `ObserverFailureSink` and cannot change a
message result or delivery outcome. If that emergency sink also throws, the
last failure is suppressed at the documented final drop boundary.

## Register every execution path

Pass the same observer and sinks to the composition that builds both producers
and workers. `PostgresRuntime::create()` wires them into both paths:

```php
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    observer: new PsrLogRuntimeObserver($logger),
    runtimeFailureSink: new PsrLogRuntimeFailureSink($logger),
    observerFailureSink: $emergencySink,
);
```

`NullRuntimeObserver`, `NullRuntimeFailureSink`, and
`NullObserverFailureSink` are explicit opt-outs. For manual composition, pass
the observer to both `DefaultMessageBus` and `DeliveryWorkerRuntime`; otherwise
one side of the lifecycle will be invisible.

## Event and failure semantics

- Success and lifecycle events expose versioned typed fields such as message,
  delivery, attempt, target, worker/profile, duration, and outcome when the
  event type requires them.
- Failure events retain stable `MBD` code/stage, failure class, safe summary,
  category, and non-secret fingerprint. Use the code to find the boundary.
- `PsrLogRuntimeFailureSink` places the exact process-local exception object in
  PSR-3 context key `exception`; the paired portable `RuntimeEvent` remains
  redacted.
- Synchronous DI/handler failures are rethrown as the original object where the
  public contract permits. `CleanupFailed` and `DeliverySettlementFailed`
  retain both failures in named properties when two boundaries fail.

## Invoke, observe, and verify

The shared observer example records a complete inline dispatch lifecycle:

```bash
php vendor/romanfedorskij/message-bus/examples/observer/run.php
# dispatch_started,dispatch_completed
```

Adapter tests should additionally force a handler failure and assert the safe
event has `MBD105`/`handler_execution` without the exception message, while the
trusted failure sink receives the same throwable object. Make the observer,
runtime sink, and emergency sink throw in separate tests and prove that none
replaces the primary handler/DI/settlement outcome.

Exact fields are listed in the
[runtime event reference](../reference/runtime-events.md), and exact signatures
in the [public API](../reference/public-api.md); source remains normative.
