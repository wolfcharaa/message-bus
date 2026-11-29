---
doc_id: operations.doctor
contract_revision: 2
---

# Preflight через `doctor`

`doctor` — read-only проверка конкретного развернутого registry artifact и
переданной приложением runtime topology. Команда ничего не компилирует, не
сканирует исходники, не применяет migrations и не меняет состояние workers.

## Подключение

В существующий Symfony Console application передайте те же catalog и adapters,
которые использует runtime:

```php
use Wolfcharaa\MessageBus\Adapter\Symfony\Console;

Console::registerDoctor(
    application: $application,
    artifactPath: $artifactPath,
    policies: $policies,
    profiles: $profiles,
    schema: $runtime->schemaManager,
    control: $runtime->workerControl,
    workerStaleAfterSeconds: 30,
    expectedApplicationBuildId: $releaseBuildId,
    idempotency: $idempotency,
);
```

`artifactPath`, `DeliveryPolicies` и `WorkerProfiles` обязательны. Если
`PostgresSchemaManager` или `WorkerControlOperations` не переданы, соответствующая
секция имеет `not_configured`; библиотека не ищет их в DI-контейнере.
`expectedApplicationBuildId` обязателен для release gate: без него artifact
можно проверить на целостность, но нельзя доказать соответствие желаемому
release, поэтому общий status будет `warn`. Передавайте тот же
`IdempotencyRuntime`, что и в `PostgresRuntime::create()`; иначе idempotent route
корректно завершит preflight с `MBC005`.

Для pre-start проверки не передавайте `control`: worker section будет
`not_configured`, остальные gates останутся blocking. Для live проверки
передайте `WorkerControlOperations`; отсутствие/stale workers даёт `warn`, а
build/fingerprint mismatch — `fail`.

```bash
php bin/console doctor --format=json
```

## Что доказывает результат

- `library.version` — версия фактически запущенного package;
- `registry` — путь, fingerprint, content hash, application build ID, requested
  build ID, признак его проверки и количество message/handler bindings по ролям;
- `runtime_configuration` — полный `DeliveryRoutes` plan против переданных
  policies, profiles и idempotency runtime; diagnostics используют `MBC`;
- `delivery` — exact enum references зарегистрированных profiles и policies;
- `schema_state` — совпадение migration manifest и database catalog, если
  schema adapter подключён;
- `optional_adapters` — доступность PostgreSQL, PCNTL, POSIX, Composer parser и
  Symfony Console без превращения отсутствующей optional capability в failure;
- `workers` — live status и точные несовпадения worker `build_id` либо
  `registry_fingerprint` с deployed artifact.

Передавайте `RegistryArtifact::$applicationBuildId` в worker supervisor как
`buildId`, а `CompiledRegistry::$fingerprint` как `registryHash`. Иначе `doctor`
называет worker, поле, ожидаемое и фактическое значение и завершает работу с 2.

Exit code `0` означает отсутствие blocking failure. Общий `status: warn`
используется, когда desired build ID не передан, live workers отсутствуют/stale
либо artifact не содержит build ID; `ready` при этом остаётся `true`. Exit code
`2` и `ready: false` означают повреждённый/отсутствующий artifact,
schema/backend failure либо desired-build/runtime-plan/worker identity mismatch.
Вложенный `MBCLI` error содержит stage, subject и
exception type, но не раскрывает произвольный exception message с credentials.

Release gate обязан требовать одновременно exit code `0` и общий
`status: pass`. `warn` полезен оператору, но не доказывает полный контракт
release identity/topology.
