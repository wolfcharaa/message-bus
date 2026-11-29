---
doc_id: guides.metadata-enrichment
contract_revision: 2
---

# Metadata enrichment

Use application metadata for small portable values that every target may need
across a process boundary, such as a tenant or actor identifier. Put business
payload in the message itself, process-local services in DI, and secrets in a
secret store. Metadata is persisted with durable deliveries and is therefore a
wire/audit contract.

## Declare and implement

`MetadataSchema` is the exact allowlist. `MetadataEnricher` is a pure hook that
runs once for every dispatched message and returns only scalar/null values:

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

The hook cannot replace library-owned message/correlation/causation IDs or
timestamps. Undeclared keys fail before handler invocation or durable
acceptance. Nested arrays/objects are outside the declared return contract, and
the complete application metadata JSON is limited to 16 KiB.

## Register and invoke

Pass the schema and enricher to the bus composition used by producers. The
standard PostgreSQL factory exposes both named arguments:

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

Each nested dispatch is enriched for its own message. The library preserves
correlation and causation automatically, but does not implicitly copy arbitrary
parent application metadata; the enricher must return every required child
value.

Read values through the handler context:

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

## Observe and verify

The custom-context example uses an allowlisted `tenant` value end to end:

```bash
php vendor/romanfedorskij/message-bus/examples/custom-context/run.php
# example
```

Add tests for a permitted value, an undeclared key, an oversized metadata set,
and the durable round trip. Inspect the persisted/decoded `MessageMetadata`
rather than only checking that the enricher was called. Adding, removing, or
changing the meaning of a persisted key requires migration and retention
review; never place access tokens, cookies, raw headers, or personal payloads
in this channel.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
