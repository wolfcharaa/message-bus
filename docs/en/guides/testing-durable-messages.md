---
doc_id: guides.testing-durable-messages
contract_revision: 3
---

# Testing durable messages

Use `InMemoryDeliveryBackend` for deterministic application tests of routing,
acceptance, handler execution, retry categories, cancellation, recovery, and
status transitions inside one PHP process. It deliberately loses all state on
process exit and cannot prove PostgreSQL transactions, locks, fencing under
real concurrency, or supervisor behavior.

Do not remove `#[Delivery]` or replace a durable route with inline execution in
tests. Compile and compose the same typed profile/policy contract as production.

## Compose the test runtime

The shortest representative fixture keeps one backend instance shared by bus
and worker:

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

Use a test clock and deterministic public `IdentityGenerator` implementation
when assertions need exact IDs/times. Keep application middleware, contexts,
failure classifiers, observer, and idempotency capability in this fixture when
the scenario depends on them.

## Invoke and assert the two phases

Dispatch proves acceptance only; the handler must not have run yet. Execute one
worker iteration explicitly and then inspect terminal state:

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

A durable Event uses the same acceptance/worker split. An Event is inline only
when its exact handler has no `#[Delivery]`, exactly as in production.

## Negative and lifecycle cases

Add focused scenarios for the behavior your application relies on:

- handler or DI failure: assert the original throwable/failure sink plus the
  retained category and diagnostic stage;
- retry: advance the test clock, run another iteration, and assert policy
  budget/exhaustion;
- cancellation: distinguish accepted cancellation from a cooperative running
  request;
- lease loss: advance past expiry and call `recoverExpired()`; expect
  `retry_wait` only for a validated safe lost-attempt policy, otherwise
  `outcome_unknown`;
- replay/pruning: prove the original history and bounded dry-run semantics.

## Verify the boundaries the double cannot prove

Run the ordinary unit suite for the in-memory fixture, then use PostgreSQL
integration and process suites for database/process guarantees:

```bash
vendor/bin/phpunit --do-not-cache-result
vendor/bin/phpunit -c phpunit.integration.xml.dist --do-not-cache-result
vendor/bin/phpunit -c phpunit.process.xml.dist --do-not-cache-result
```

Custom backend authors must also run the packaged
[durable conformance suite](custom-delivery-backend.md). A passing in-memory
test is never evidence of crash safety, cross-process visibility, or production
persistence.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
