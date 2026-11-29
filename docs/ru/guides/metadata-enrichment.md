---
doc_id: guides.metadata-enrichment
contract_revision: 2
---

# Metadata enrichment

Используйте application metadata для небольших portable values, которые нужны
target после перехода process boundary, например tenant или actor ID. Business
payload должен находиться в message, process-local services — в DI, secrets —
в secret store. Metadata сохраняется вместе с durable deliveries и поэтому
является wire/audit contract.

## Declaration и implementation

`MetadataSchema` задаёт exact allowlist. `MetadataEnricher` — pure hook,
который вызывается один раз для каждого dispatched message и возвращает только
scalar/null values:

```php
use Wolfcharaa\MessageBus\Metadata\MetadataEnricher;
use Wolfcharaa\MessageBus\Metadata\MetadataSchema;

final readonly class TenantMetadata implements MetadataEnricher
{
    public function __construct(private TenantScope $scope) {}

    public function enrich(object $message): array
    {
        return [
            'tenant' => $this->scope->requiredTenantId(),
            'initiated_by' => $this->scope->actorId(),
        ];
    }
}

$metadataSchema = new MetadataSchema(['tenant', 'initiated_by']);
$metadataEnricher = new TenantMetadata($tenantScope);
```

Hook не может заменить library-owned message/correlation/causation IDs или
timestamps. Undeclared keys fail-closed отклоняются до handler invocation или
durable acceptance. Nested arrays/objects не входят в return contract, а весь
JSON application metadata ограничен 16 KiB.

## Регистрация и вызов

Передайте schema и enricher в producer bus composition. Standard PostgreSQL
factory предоставляет оба named arguments:

```php
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    metadataSchema: $metadataSchema,
    metadataEnricher: $metadataEnricher,
);

$runtime->bus->dispatch($message);
```

Каждый nested dispatch обогащается для собственного message. Library
автоматически сохраняет correlation и causation, но не копирует произвольную
application metadata parent; enricher обязан вернуть все нужные child values.

Handler читает значения через context:

```php
#[Handler]
public function __invoke(GenerateInvoice $command, MessageContext $context): void
{
    $tenant = $context->metadata()->application['tenant'] ?? null;
    if (!is_string($tenant)) {
        throw new LogicException('Tenant metadata is missing.');
    }
}
```

## Наблюдение и проверка

Custom-context example проводит allowlisted `tenant` end to end:

```bash
php vendor/romanfedorskij/message-bus/examples/custom-context/run.php
# example
```

Добавьте tests для разрешённого value, undeclared key, oversized metadata и
durable round trip. Проверяйте persisted/decoded `MessageMetadata`, а не только
факт вызова enricher. Добавление, удаление или изменение смысла persisted key
требует migration/retention review; не помещайте access tokens, cookies, raw
headers или personal payloads в этот channel.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
