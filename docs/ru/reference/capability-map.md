---
doc_id: reference.capability-map
contract_revision: 6
---

# Capability map

Карта связывает задачу consumer-а с публичной границей и владельцем.

- Sync orchestration → `MessageBus`, compiler/artifact; host владеет DI и handler services.

- Durable PostgreSQL → backend/schema/worker/control; host владеет credentials, deploy и process supervisor.

- Framework composition → PSR-11 handler resolver, codecs из registry,
  `PostgresRuntime` и встраиваемые Symfony commands; host по-прежнему владеет
  service definitions, lifetime PDO/process, routes, policies и моментом migrations.

- Extension → только `@api spi`; custom adapter не импортирует `Internal`.

- Перехват handler → [handler middleware](../guides/handler-middleware.md); host
  владеет global objects и DI services, binding — локальными class references,
  durable policy — своей persisted attempt-level цепочкой.

- Testing → in-memory profile для semantics плюс PostgreSQL/process suites для persistence и fork guarantees.

- Быстрое подключение handlers → [Composer directory discovery](../getting-started/composer-directory-discovery.md);
  host владеет roots, environment flag, artifact path и worker restart.

- Диагностика → [руководство по разбору](../guides/troubleshooting-diagnostics.md)
  задаёт порядок действий, а [справочник](diagnostics.md) — точное значение и
  исправление каждого `MBR`, `MBC`, `MBD` и `MBCLI`.

- Preflight выпуска → read-only [doctor](../operations/doctor.md) сверяет
  package/artifact/build identity, topology, schema и live workers; host явно
  передаёт application-owned policies, profiles и optional adapters.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
