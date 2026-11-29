---
doc_id: guides.custom-context
contract_revision: 2
---

# Custom MessageContext

Используйте встроенный `MessageContext`, если handler нужны только nested
dispatch, portable metadata или cooperative cancellation. Создавайте custom
context, когда нескольким handlers нужен типизированный application view,
полученный из этих capabilities, например обязательный tenant ID. Context
существует только на время invocation, не является service container и не
сохраняется.

## Реализация и размещение context

Храните interface/value/factory в application-коде. Factory получает
ограниченный `MessageContextSeed`, поэтому value делегирует базовые
capabilities и получает application data из validated metadata:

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

Не помещайте PDO, container, request objects или другие непереносимые values в
message metadata ради доступа из context. Process-local services должны
оставаться обычными DI dependencies handler.

## Регистрация для compiler и runtime

Handler запрашивает exact context вторым параметром:

```php
#[Handler]
public function __invoke(CurrentTenant $query, TenantContext $context): string
{
    return $context->tenant();
}
```

Используйте один resolver при compilation и runtime. Для fixed application
подходит `MessageContextFactories`; scoped container adapter может вместо него
реализовать `MessageContextFactoryResolver`:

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

Compiler записывает exact requested type. Composition падает до dispatch, если
runtime resolver не содержит эту factory; возврат factory неправильного context
type также fail-closed завершается во время invocation.

## Вызов, наблюдение и проверка

Используйте обычный bus dispatch; library создаёт один context на invocation
handler. Nested `dispatch()` сохраняет correlation/causation semantics, а
`cancellation()` даёт cooperative signal текущего attempt.

Общий example одновременно настраивает обязательную metadata `tenant` и
проверяет возвращённое typed value:

```bash
php vendor/romanfedorskij/message-bus/examples/custom-context/run.php
# example
```

В application tests также удалите factory и проверьте отказ registry/runtime
composition. Для durable handler выполните тот же context через
`DeliveryWorkerRuntime`, не ограничивайтесь inline query path.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
