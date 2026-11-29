---
doc_id: guides.atomic-idempotency
contract_revision: 4
---

# Atomic idempotency

Выбирайте atomic idempotency для durable handler, если защищаемый application
effect может завершиться в той же database transaction, что и idempotency
record. Resolver создаёт стабильный target-scoped key и versioned fingerprint
business intent; boundary владеет claim, effect и completion.

Этот контракт не делает произвольный HTTP-вызов exactly-once. Для удалённой
мутации дополнительно нужен стабильный idempotency key, который понимает и
хранит удалённая система. Если локальный effect не использует ту же PDO
connection и transaction boundary, не называйте его atomic.

## Реализуйте и разместите identity resolver

Храните resolver в application-коде рядом с message contract. Нормализуйте
business key и включите в fingerprint каждое поле, изменение смысла которого
должно считаться conflict:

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

Изменение canonical intent format — versioned compatibility decision; не
переинтерпретируйте сохранённые keys незаметно. Persistence хранит digest, а не
raw application key.

## Зарегистрируйте точный target и boundary

Пометьте выбранную policy как idempotent, свяжите один resolver со стабильным
`bindingId` handler и передайте полный runtime capability в composition root:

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

`RuntimeConfigurationRule` отклоняет duplicate, missing, unknown и неточные
target declarations до старта workers. PostgreSQL boundary обязан владеть
outer transaction. Защищаемые database writes handler должны использовать тот
же `$pdo`; другая connection или отдельно committed effect разрушает atomicity.

## Выполнение и наблюдаемый результат

| Сценарий | Наблюдаемый результат |
| --- | --- |
| Новый key и intent | Effect и completed record фиксируются вместе; результат — `executed`. |
| Тот же key и fingerprint | Effect пропускается, результат — `replayed`, а `retainUntil` продлевается до нового safety horizon. |
| Тот же key и другой fingerprint | Вызов fail-closed завершается conflict; это не cached success. |
| Effect бросает исключение | Effect и claim откатываются вместе. Следующий attempt с тем же intent может выполниться нормально. |
| Retention до истечения horizon | `pruneExpired(..., execute: false)` возвращает только dry-run; records не меняются. |
| Retention после horizon | Execute-pruning удаляет только eligible completed records ограниченным batch. |

Retention должен покрывать maximum delivery elapsed time, operational replay
window и configured safety margin. Replay `outcome_unknown` разрешён только
внутри сохранённого replay window исходной delivery; позднее изменение policy
не расширяет исторический horizon.

## Проверка adapter

Общий offline example намеренно сообщает своё ограничение:

```bash
php vendor/romanfedorskij/message-bus/examples/idempotency/run.php
# executed,replayed,1,incomplete-test-fake
```

`ReplayOnlyMemoryIdempotencyFake` демонстрирует только same-intent replay. Это
не production adapter: он намеренно не заявляет conflict, rollback, retention,
concurrency или crash safety.

Для adapter создайте bootstrap, возвращающий boundary, maintenance adapter,
attempt/effect/effect-count closures и prune cutoff по контракту
[`resources/conformance/README.md`](../../../resources/conformance/README.md).
Направьте его на disposable state и запустите packaged suite:

```bash
export MESSAGE_BUS_IDEMPOTENCY_CONFORMANCE_BOOTSTRAP=/app/tests/message-bus/idempotency-conformance.php
php vendor/romanfedorskij/message-bus/resources/conformance/run-idempotency-boundary.php
# {"schema":1,"same_intent":"passed","conflicting_intent":"passed","rollback_retry":"passed","retention":"passed"}
```

Успешный suite доказывает same-intent replay, conflict, rollback неуспешного
effect с последующим retry и retention dry-run/execution. Adapter CI должен
дополнительно проверять concurrency, process crash, connection loss,
commit-acknowledgement loss и host transaction integration на каждой
поддерживаемой версии database.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
