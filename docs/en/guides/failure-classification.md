---
doc_id: guides.failure-classification
contract_revision: 2
---

# Handler failure classification

`FailureClassifier` decides whether a worker may retry an attempt after a
handler exception. It does not replace `DeliveryPolicy`: the classifier selects
the category, while the policy bounds attempts, delays, and total elapsed time.

Without an application classifier, an unknown `Throwable` receives
`FailureCategory::Retryable`. Applications must therefore classify validation
and authorization failures explicitly and review handlers with external side
effects especially carefully.

## Implementation and registration

The complete executable example is
[`examples/failure-classifier/run.php`](../../../examples/failure-classifier/run.php).
A minimal classifier returns a category for known failures and `null` for the
documented retryable fallback:

```php
use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\Delivery\FailureClassifier;

final readonly class AppFailureClassifier implements FailureClassifier
{
    public function classify(\Throwable $failure): ?FailureCategory
    {
        return match (true) {
            $failure instanceof ValidationFailed => FailureCategory::Terminal,
            $failure instanceof RemoteServiceUnavailable => FailureCategory::Retryable,
            default => null,
        };
    }
}
```

Pass the chain to the same process-local composition that creates the worker:

```php
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresRuntime;
use Wolfcharaa\MessageBus\Delivery\FailureClassifiers;

$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    failureClassifiers: new FailureClassifiers(new AppFailureClassifier()),
);
```

The classifier is application-owned and must not perform I/O. If it throws,
the attempt is retained as `classifier_error`; the original handler failure
remains the related failure and is passed to `RuntimeFailureSink`.

## An external mutation may have completed

When a handler has started an external mutation and a timeout or disconnect
makes its result unknowable, throw the public built-in wrapper instead of
teaching every application classifier the same safety rule:

```php
use Wolfcharaa\MessageBus\Exception\OutcomeUnknownDeliveryFailure;

try {
    $gateway->post($request);
} catch (\Throwable $cause) {
    throw new OutcomeUnknownDeliveryFailure($cause);
}
```

Use this wrapper only after the effect may have happened. Its fixed public
message does not expose the remote exception text; `getPrevious()` retains the
original cause for the process-local `RuntimeFailureSink`. The built-in worker
classifier selects `FailureCategory::OutcomeUnknown` before the application
classifier runs. The backend persists terminal `outcome_unknown`, so an
ordinary retry is not scheduled even when the delivery policy has attempts
remaining. A later operator replay is a separate, explicitly idempotent action.

## Retry safety boundaries

| Situation | Category/action |
| --- | --- |
| Input failure which another attempt cannot fix | `Terminal` |
| Transient failure before a confirmed external effect | `Retryable` within the policy budget |
| Incompatible persisted payload/target | Built-in `Incompatible`; the application classifier is not invoked |
| Cancellation | Built-in `Cancelled` |
| Timeout/disconnect after a possible external POST | Throw `OutcomeUnknownDeliveryFailure`; the application classifier is not invoked |
| Lost lease/process | `outcome_unknown`; `retryLostAttempts` requires a proven idempotency boundary |

A classifier cannot make external HTTP, email, or payment effects exactly once.
A stable key must cross the durable message and remote service, and an unknown
outcome must not become a global retry.

Run the example with:

```bash
php vendor/romanfedorskij/message-bus/examples/failure-classifier/run.php
# terminal,retryable,classifier_error,outcome_unknown
```

Use `FailureDiagnostic`, runtime events, and the
[diagnostics reference](../reference/diagnostics.md) for retained results, not
an arbitrary exception string.
