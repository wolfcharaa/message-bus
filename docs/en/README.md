---
doc_id: index
contract_revision: 2
---

# MessageBus documentation

Choose the task that begins your integration. Every page below targets the
current package release line and leads to a public API or an executable
example.

## First run

- [Queue-free orchestration](getting-started/orchestration.md)
- [Durable PostgreSQL runtime](getting-started/durable-postgres.md)
- [Composer class discovery](getting-started/composer-directory-discovery.md)

## Library model

- [Messages and handlers](concepts/messages-and-handlers.md)
- [Delivery and attempts](concepts/delivery-and-attempts.md)
- [Registry and artifact](concepts/registry-and-artifact.md)
- [Metadata and codecs](concepts/metadata-and-codecs.md)
- [Workers and processes](concepts/workers-and-processes.md)

## Configuration and extension

- [Delivery policies](guides/delivery-policies.md)
- [Handler middleware](guides/handler-middleware.md)
- [Failure classification](guides/failure-classification.md)
- [Codecs and upcasters](guides/codecs-and-upcasters.md)
- [Atomic idempotency](guides/atomic-idempotency.md)
- [Custom context](guides/custom-context.md)
- [Metadata enrichment](guides/metadata-enrichment.md)
- [Runtime observer](guides/runtime-observer.md)
- [Custom delivery backend](guides/custom-delivery-backend.md)
- [Testing durable messages](guides/testing-durable-messages.md)
- [Troubleshooting diagnostics](guides/troubleshooting-diagnostics.md)
- [Correction examples for every diagnostic](guides/diagnostic-examples.md)
- [Localizing diagnostic headlines](guides/localizing-diagnostics.md)

## Operations

- [Release preflight with doctor](operations/doctor.md)
- [PostgreSQL schema installation](operations/postgres-installation.md)
- [Worker profiles](operations/worker-profiles.md)
- [Pause and resume](operations/pause-resume.md)
- [Status, cancel and replay](operations/status-cancel-replay.md)
- [Recovery and pruning](operations/recovery-and-pruning.md)

## Migration and reference

- [Migration from v6 to v7](migration/v6-to-v7.md)
- [Capability map](reference/capability-map.md)
- [Configuration](reference/configuration.md)
- [CLI](reference/cli.md)
- [Diagnostics](reference/diagnostics.md)
- [Delivery states](reference/delivery-states.md)
- [Runtime events](reference/runtime-events.md)
- [Database schema](reference/database-schema.md)
- [Public PHP API](reference/public-api.md)
