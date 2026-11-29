---
doc_id: guides.atomic-idempotency
contract_revision: 4
---

# Atomic idempotency

Choose atomic idempotency for a durable handler whose protected application
effect can commit in the same database transaction as the idempotency record.
The resolver supplies a stable target-scoped key and a versioned fingerprint
of the business intent; the boundary owns claim, effect, and completion.

This contract does not make an arbitrary HTTP call exactly once. A remote
mutation additionally needs a stable idempotency key understood and retained
by that remote system. If the local effect cannot use the boundary's exact PDO
connection and transaction, do not advertise it as atomic.

## Implement and place the identity resolver

Keep the resolver in application code beside the message contract. Normalize
the business key and fingerprint every field whose changed meaning must be a
conflict:

```php
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentity;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolver;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyKey;
use Wolfcharaa\MessageBus\Idempotency\IntentFingerprint;

final readonly class ChargeCardIdentity implements IdempotencyIdentityResolver
{
    public function resolve(Message $message, string $targetId): IdempotencyIdentity
    {
        if (!$message instanceof ChargeCard || $targetId !== 'command.charge-card') {
            throw new LogicException('Unexpected idempotency target.');
        }

        $intent = json_encode([
            'amount_minor' => $message->amountMinor,
            'currency' => $message->currency,
            'order_id' => $message->orderId,
        ], JSON_THROW_ON_ERROR);

        return new IdempotencyIdentity(
            $targetId,
            new IdempotencyKey('order:' . $message->orderId),
            new IntentFingerprint('sha256', 1, hash('sha256', $intent)),
        );
    }
}
```

Changing the canonical intent format is a versioned compatibility decision;
do not silently reinterpret retained keys. Persistence stores only the key
digest, not the raw application key.

## Register the exact target and boundary

Mark the selected policy idempotent, bind one resolver to the handler's stable
`bindingId`, and pass the complete runtime capability at composition:

```php
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresAtomicIdempotencyBoundary;
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresRuntime;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicies;
use Wolfcharaa\MessageBus\Delivery\DeliveryPolicy;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyIdentityResolvers;
use Wolfcharaa\MessageBus\Idempotency\IdempotencyRuntime;
use Wolfcharaa\MessageBus\Idempotency\TargetIdempotencyResolver;

$policies = new DeliveryPolicies([
    new DeliveryPolicy(
        AppPolicy::Charge,
        maxAttempts: 4,
        maxElapsedSeconds: 3_600,
        idempotent: true,
        idempotencyRetentionSeconds: 86_400,
        replayWindowSeconds: 3_600,
    ),
]);
$idempotency = new IdempotencyRuntime(
    new IdempotencyIdentityResolvers([
        new TargetIdempotencyResolver('command.charge-card', new ChargeCardIdentity()),
    ]),
    new PostgresAtomicIdempotencyBoundary($pdo),
);
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    idempotency: $idempotency,
);
```

`RuntimeConfigurationRule` rejects duplicate, missing, unknown, or non-exact
target declarations before workers start. The PostgreSQL boundary must own its
outer transaction. The handler's protected database writes must use the same
`$pdo`; another connection or a separately committed effect breaks atomicity.

## Execute and observe

| Case | Observable result |
| --- | --- |
| New key and intent | The effect and completed record commit together; result is `executed`. |
| Same key and same fingerprint | The effect is skipped, result is `replayed`, and `retainUntil` is extended to the new safety horizon. |
| Same key and different fingerprint | The call fails closed with a conflict; it is never treated as cached success. |
| Effect throws | The effect and claim roll back together. A later attempt with the same intent may execute normally. |
| Retention before its horizon | `pruneExpired(..., execute: false)` reports only a dry-run; no record changes. |
| Retention after its horizon | Executed pruning removes only eligible completed records in a bounded batch. |

Retention must cover maximum delivery elapsed time, the operational replay
window, and the configured safety margin. Replaying `outcome_unknown` is
allowed only inside the original delivery's persisted replay window; changing
a policy later cannot widen that historical horizon.

## Verify an adapter

The shared offline example intentionally prints its limitation:

```bash
php vendor/romanfedorskij/message-bus/examples/idempotency/run.php
# executed,replayed,1,incomplete-test-fake
```

`ReplayOnlyMemoryIdempotencyFake` demonstrates same-intent replay only. It is
not a production adapter and deliberately does not claim conflict, rollback,
retention, concurrency, or crash safety.

For an adapter, create a bootstrap that returns the boundary, maintenance
adapter, attempt/effect/effect-count closures, and prune cutoff described in
[`resources/conformance/README.md`](../../../resources/conformance/README.md).
Point it at disposable state and run the packaged suite:

```bash
export MESSAGE_BUS_IDEMPOTENCY_CONFORMANCE_BOOTSTRAP=/app/tests/message-bus/idempotency-conformance.php
php vendor/romanfedorskij/message-bus/resources/conformance/run-idempotency-boundary.php
# {"schema":1,"same_intent":"passed","conflicting_intent":"passed","rollback_retry":"passed","retention":"passed"}
```

Passing this suite proves same-intent replay, conflict, failed-effect rollback
followed by retry, and retention dry-run/execution. Adapter CI must additionally
exercise concurrency, process crash, connection loss, commit-acknowledgement
loss, and host transaction integration on every supported database version.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
