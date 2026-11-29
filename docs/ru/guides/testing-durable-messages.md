---
doc_id: guides.testing-durable-messages
contract_revision: 3
---

# Тестирование durable messages

Используйте `InMemoryDeliveryBackend` для deterministic application tests
routing, acceptance, handler execution, retry categories, cancellation,
recovery и status transitions внутри одного PHP process. Он намеренно теряет
state при завершении process и не доказывает PostgreSQL transactions, locks,
fencing при реальной concurrency или supervisor behavior.

Не удаляйте `#[Delivery]` и не заменяйте durable route на inline execution в
tests. Компилируйте и собирайте тот же typed profile/policy contract, что и в
production.

## Сборка test runtime

Кратчайший representative fixture использует один backend instance для bus и
worker:

```php
$registry = (new RegistryCompiler())
    ->compile(new ExplicitClassSource([RegisterUser::class, RegisterUserHandler::class]))
    ->requireRegistry();
$handlers = new HandlerServices([
    RegisterUserHandler::class => $handler = new RegisterUserHandler(),
]);
$routes = DeliveryRoutes::fromRegistry($registry);
$policies = new DeliveryPolicies([
    new DeliveryPolicy(AppPolicy::Default, maxAttempts: 2),
]);
$profiles = new WorkerProfiles([
    new WorkerProfile(AppProfile::Default),
]);
$codecs = MessageCodecs::fromRegistry($registry);
$backend = new InMemoryDeliveryBackend($clock, $identities);
$bus = new DefaultMessageBus(
    registry: $registry,
    handlers: $handlers,
    routes: $routes,
    durable: new DurableRuntime($backend, $codecs, $policies, $profiles),
    clock: $clock,
    identities: $identities,
);
$worker = new DeliveryWorkerRuntime(
    backend: $backend,
    codecs: $codecs,
    registry: $registry,
    handlers: $handlers,
    dispatcher: $bus,
    clock: $clock,
);
```

Используйте test clock и deterministic public `IdentityGenerator`
implementation, если assertions зависят от exact IDs/times. Сохраняйте в
fixture application middleware, contexts, failure classifiers, observer и
idempotency capability, когда они влияют на scenario.

## Вызов и assertions двух фаз

Dispatch доказывает только acceptance; handler ещё не должен выполниться.
Явно выполните одну worker iteration и затем проверьте terminal state:

```php
$receipt = $bus->dispatch(new RegisterUser('ada@example.test'));
self::assertInstanceOf(CommandReceipt::class, $receipt);
self::assertSame(PublicationOutcome::Accepted, $receipt->entry->outcome);
$deliveryId = $receipt->entry->deliveryId;
self::assertNotNull($deliveryId);
self::assertSame(0, $handler->calls);

self::assertSame(
    WorkerIteration::Succeeded,
    $worker->runOnce(new WorkerProfile(AppProfile::Default), 'worker:test'),
);
self::assertSame(1, $handler->calls);
self::assertSame(DeliveryState::Succeeded, $backend->status($deliveryId)?->state);
```

Durable Event использует то же разделение acceptance/worker. Event выполняется
inline только когда его exact handler не содержит `#[Delivery]`, как и в
production.

## Negative и lifecycle cases

Добавьте focused scenarios для поведения приложения:

- handler или DI failure: проверьте исходный throwable/failure sink, retained
  category и diagnostic stage;
- retry: сдвиньте test clock, выполните следующую iteration и проверьте policy
  budget/exhaustion;
- cancellation: различайте accepted cancellation и cooperative running
  request;
- lease loss: сдвиньте время за expiry и вызовите `recoverExpired()`; ожидайте
  `retry_wait` только для validated safe lost-attempt policy, иначе
  `outcome_unknown`;
- replay/pruning: докажите original history и bounded dry-run semantics.

## Проверка boundaries, недоступных double

Запускайте обычный unit suite для in-memory fixture, затем PostgreSQL
integration/process suites для database/process guarantees:

```bash
vendor/bin/phpunit --do-not-cache-result
vendor/bin/phpunit -c phpunit.integration.xml.dist --do-not-cache-result
vendor/bin/phpunit -c phpunit.process.xml.dist --do-not-cache-result
```

Авторы custom backend также запускают packaged
[durable conformance suite](custom-delivery-backend.md). Успешный in-memory test
никогда не доказывает crash safety, cross-process visibility или production
persistence.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
