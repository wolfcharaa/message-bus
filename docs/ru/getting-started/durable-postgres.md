---
doc_id: getting-started.durable-postgres
contract_revision: 4
---

# Durable delivery в PostgreSQL

Этот путь добавляет Command, durable Event, PostgreSQL storage, PCNTL supervisor и operator control к тому же registry contract.

- Примените immutable SQL artifacts отдельным deploy-шагом и выполните `schema:validate` до запуска producer/worker.

- Command считается успешным после `accepted` или `staged`, но не после выполнения handler.

- Worker использует отдельное runtime-соединение без чужой транзакции; child создаёт process-local resources после fork.

- Для package-owned wiring используйте `PostgresRuntime::create()`. Он
  возвращает bus, worker, backend, schema manager, delivery
  operations/maintenance, idempotency maintenance и worker control, собранные
  вокруг одного PDO и registry. Статический route объявляется рядом с точным
  методом durable handler; `RegistryCompiler` проверяет его и сохраняет в
  artifact:

```php
enum AppWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
    case Email = 'email';
}

enum AppDeliveryPolicy: string implements DeliveryPolicyId
{
    case Standard = 'standard';
    case Email = 'email';
}

#[Handler(bindingId: 'command.send-welcome')]
#[Delivery(AppWorkerProfile::Email, AppDeliveryPolicy::Email)]
public function __invoke(SendWelcome $command): void
{
}
```

  У `Delivery` нет строкового mode: для Command он обязателен и всегда означает
  durable; Query/Request его запрещают; Event без него выполняется inline, а с
  ним — durable. `bindingId` остаётся стабильной идентичностью получателя, а
  `AppWorkerProfile::Email` выбирает очередь и worker pool.

  Один раз скомпонуйте точные enum cases. Для одной доставки выбирается одна
  policy; несколько поведений по-прежнему образуются ordered middleware:

```php
$profiles = new WorkerProfiles([
    new WorkerProfile(AppWorkerProfile::Default),
    new WorkerProfile(AppWorkerProfile::Email, parallelism: 4),
]);

$policies = new DeliveryPolicies([
    new DeliveryPolicy(AppDeliveryPolicy::Standard),
    new DeliveryPolicy(
        AppDeliveryPolicy::Email,
        maxAttempts: 5,
        retryDelaySeconds: 30,
    ),
]);

$runtime = PostgresRuntime::create(
    pdo: $processLocalPdo,
    registry: $registry,
    handlers: $handlerResolver,
    policies: $policies,
    profiles: $profiles,
    schema: 'application',
);

$receipt = $runtime->bus->dispatch($command);
$iteration = $runtime->worker->runOnce(
    $profiles->get(AppWorkerProfile::Email),
    $workerId,
);
```

  Host по-прежнему создаёт и закрывает PDO, применяет migrations отдельным
  deploy-шагом, выбирает policies/profiles и строит новый runtime после каждого
  fork. В child нельзя передавать унаследованный parent PDO. Канонические
  registry, routes и worker topology доступны как `$runtime->registry`,
  `$runtime->routes` и `$runtime->profiles`; для correlation процесса/build
  используйте registry fingerprint.

- Передавайте `routes: $explicitRoutes` только как осознанный test/dynamic
  override. `PostgresRuntime::create()` проверяет оба пути по точным enum cases
  policy/profile, roles и idempotency до создания backend.
  Незарегистрированный profile завершает startup с `MBC013`, прежде чем
  producer сможет поставить работу в очередь без настроенного пула. Фактическая
  живость процессов остаётся операционной проверкой heartbeat/status.

- Backed values enum должны быть стабильными и уникальными. Registry artifact
  хранит enum class, case и value; durable rows сохраняют profile value и
  resolved snapshot policy. Переименование class/case либо изменение value —
  compatibility change: retained work надо завершить/мигрировать и artifact
  пересобрать.

- Из корня host-проекта запустите установленный example на disposable
  PostgreSQL; Composer не наследует scripts зависимостей:

```bash
MESSAGE_BUS_EXAMPLE_PGSQL_DSN='pgsql:host=127.0.0.1;port=5432;dbname=message_bus_example' \
MESSAGE_BUS_EXAMPLE_PGSQL_USER='message_bus' \
MESSAGE_BUS_EXAMPLE_PGSQL_PASSWORD='message_bus' \
MESSAGE_BUS_EXAMPLE_PGSQL_SCHEMA='message_bus_example' \
php vendor/romanfedorskij/message-bus/examples/durable-postgres/run.php
```

  Disposable role должен иметь право создавать schema и tables примера.
  Наблюдаемый успешный результат:

```json
{
    "receipt": "accepted",
    "worker": "succeeded",
    "status": "succeeded",
    "handler_calls": 1
}
```

  In-memory backend не доказывает persistence. Production-разделение ролей и
  host-owned migration entry point описаны в разделе
  [установки PostgreSQL schema](../operations/postgres-installation.md).

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
