---
doc_id: guides.custom-context
contract_revision: 2
---

# Custom MessageContext

Use the built-in `MessageContext` when a handler only needs nested dispatch,
portable metadata, or cooperative cancellation. Define a custom context when
several handlers need a typed application view derived from those capabilities,
for example a required tenant identifier. A context is invocation-local; it is
not a service container and is never persisted.

## Implement and place the context

Keep the interface/value/factory in application code. The factory receives the
restricted `MessageContextSeed`, so the value delegates the base capabilities
and derives application data from validated metadata:

```php
use Wolfcharaa\MessageBus\Context\CancellationSignal;
use Wolfcharaa\MessageBus\Context\MessageContext;
use Wolfcharaa\MessageBus\Context\MessageContextFactory;
use Wolfcharaa\MessageBus\Context\MessageContextSeed;
use Wolfcharaa\MessageBus\Contract\Message;
use Wolfcharaa\MessageBus\Metadata\MessageMetadata;

interface TenantContext extends MessageContext
{
    public function tenant(): string;
}

final readonly class TenantContextValue implements TenantContext
{
    public function __construct(private MessageContextSeed $seed) {}

    public function dispatch(Message $message): mixed
    {
        return $this->seed->dispatcher->dispatch($message);
    }

    public function metadata(): MessageMetadata
    {
        return $this->seed->metadata;
    }

    public function cancellation(): CancellationSignal
    {
        return $this->seed->cancellation;
    }

    public function tenant(): string
    {
        $tenant = $this->seed->metadata->application['tenant'] ?? null;
        if (!is_string($tenant) || $tenant === '') {
            throw new LogicException('Tenant metadata is missing.');
        }

        return $tenant;
    }
}

/** @implements MessageContextFactory<TenantContext> */
final readonly class TenantContextFactory implements MessageContextFactory
{
    public function create(MessageContextSeed $seed): MessageContext
    {
        return new TenantContextValue($seed);
    }
}
```

Do not store PDO, a container, request objects, or other non-portable values in
message metadata to make them reachable from a context. Process-local services
belong in the handler's normal DI dependencies.

## Register for compilation and runtime

The handler requests the exact context as its second parameter:

```php
#[Handler]
public function __invoke(CurrentTenant $query, TenantContext $context): string
{
    return $context->tenant();
}
```

Use the same resolver while compiling and running. A fixed application can use
`MessageContextFactories`; a scoped container adapter may implement
`MessageContextFactoryResolver` instead:

```php
$contexts = new MessageContextFactories([
    TenantContext::class => new TenantContextFactory(),
]);
$registry = (new RegistryCompiler($contexts))
    ->compile($classSource)
    ->requireRegistry();
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    contextFactories: $contexts,
);
```

Compilation records the exact requested type. Composition fails before
dispatch when the runtime resolver does not have that factory; a factory that
returns the wrong context type also fails closed during invocation.

## Invoke, observe, and verify

Dispatch through the ordinary bus; the library creates one context per handler
invocation. Nested `dispatch()` retains correlation/causation semantics, while
`cancellation()` exposes the attempt's cooperative signal.

The shared example also configures the required `tenant` metadata and verifies
the returned typed value:

```bash
php vendor/romanfedorskij/message-bus/examples/custom-context/run.php
# example
```

In application tests, also remove the factory once and assert that registry or
runtime composition fails. For a durable handler, exercise the same context
through `DeliveryWorkerRuntime`; do not test only an inline query path.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
