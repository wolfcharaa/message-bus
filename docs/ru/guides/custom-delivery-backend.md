---
doc_id: guides.custom-delivery-backend
contract_revision: 2
---

# Custom durable backend

Предпочитайте `PostgresDeliveryBackend`, пока у приложения нет конкретного
storage/platform ограничения, которое он не поддерживает.
`DurableDeliveryBackend` — полный port delivery state, а не enqueue/dequeue
abstraction. Framework queue без эквивалентных fencing, history, recovery и
replay не является совместимым backend.

## Реализация и владение adapter

Размещайте implementation, schema migrations, connection lifecycle и
operational tooling в infrastructure package приложения или adapter vendor.
Public port требует следующие наблюдаемые группы:

| Методы | Обязательный контракт |
| --- | --- |
| `accept()` | Атомарно сохранить canonical message и delivery; отклонить конфликт message identity/content. |
| `claim()`, `heartbeat()`, `markHandlerStarted()` | Выдать и проверить exact lease/fencing token; stale owner не может продлить lease или начать work. |
| `succeed()`, `fail()` | Ровно один раз завершить только current fenced attempt; stale/duplicate settlement возвращает `false`. |
| `status()` | Вернуть current delivery state и retained failure/attempt identity без выдуманной history. |
| `cancel()` | Различать not-found, terminal cancel before start, running request, duplicate request и already-terminal outcomes. |
| `recoverExpired()` | Обработать один bounded batch; повторять lost attempt только по persisted safe policy, иначе использовать `outcome_unknown`. |
| `replay()` | Создать новую связанную delivery из eligible retained terminal failure; сохранить replay/idempotency safety windows. |
| `prune()` | Спланировать или выполнить bounded удаление только terminal history. |

Сохраняйте policy snapshot вместе с каждой delivery. Race outcomes и
state/attempt history должны совпадать с PostgreSQL adapter. Нельзя переводить
storage error в success, скрывать lost lease или позволять mutable current
configuration переписывать retained work.

## Регистрация producer, worker и operations paths

Используйте один backend instance (или эквивалентный adapter общего storage) в
durable acceptance и worker composition:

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

Host по-прежнему владеет созданием/reset connection после fork, credentials,
schema deployment, worker topology и cadence recovery/pruning. Package владеет
state protocol, который используется через port.

## Вызов и наблюдение

Dispatch durable Command и проверьте, что `CommandReceipt` сообщает только об
acceptance. Worker запускается/supervise-ится отдельно; terminal outcome
проверяется через `status()`. Проверьте cancellation в accepted и running,
stale heartbeat/settlement, exhaustion retry budget, lost-lease recovery,
replay и retention dry-run. Одного happy enqueue/dequeue test недостаточно.

## Проверка conformance

Создайте bootstrap, возвращающий disposable backend, actor, draft factory и
lease-expiry closure по контракту
[`resources/conformance/README.md`](../../../resources/conformance/README.md),
затем запустите packaged public-contract suite:

```bash
export MESSAGE_BUS_CONFORMANCE_BOOTSTRAP=/app/tests/message-bus/backend-conformance.php
php vendor/romanfedorskij/message-bus/resources/conformance/run-durable-backend.php
# {"schema":2,"accepted":"accepted","fenced_settlement":"passed","retry_budget":"passed","cancellation":"passed","lost_recovery":"passed","prune":"passed"}
```

Успешный suite необходим, но недостаточен для production support. Adapter CI
должен также проверять concurrent claimers, process crash, connection loss,
commit-ack loss, clock/database semantics, migration с каждой поддерживаемой
schema и каждую storage version. Публикуйте эти гарантии явно.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
