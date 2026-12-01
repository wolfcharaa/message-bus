---
doc_id: guides.diagnostic-examples
contract_revision: 3
---

# Примеры исправления диагностик

<a href="../../en/guides/diagnostic-examples.md">English version</a>

Эта страница показывает неправильный PHP/config/command, прямое исправление,
место wiring и проверку для каждого из 59 стабильных кодов MessageBus. Каждый
пример называет lifecycle-этап: declaration, build, application composition
root, runtime либо operator flow. Фрагменты, помеченные как часть composition,
используют application-owned имена (`$pdo`, `$container`, enum cases), но ведут
до реального публичного constructor/factory библиотеки.

Сама диагностика уже содержит безопасные поля `owner`, `cause`, `remediation`,
`verification` и `retry_guidance`. Этот каталог нужен для наглядного сравнения
«до/после», а не для расшифровки непонятного сообщения. Полные поля и условия
смотрите в [справочнике диагностик](../reference/diagnostics.md).

## Registry (`MBR`)

### `MBR001` — класс не загружается

- Где исправлять: production `composer.json` и build-код, который создаёт `RegistryClassSource`, до вызова `RegistryCompiler::compile()`.
- Неправильно / исправление:

```diff
-"autoload": {"psr-4": {"App\\": "missing-src/"}}
+"autoload": {"psr-4": {"App\\": "src/"}}
```

```php
// После исправления autoload в application build/composition root.
$source = new ExplicitClassSource([App\Report\RebuildReportHandler::class]);
$registry = (new RegistryCompiler())->compile($source)->requireRegistry();
```

- Проверка: `composer dump-autoload --optimize --strict-psr`, затем `registry:check`.

### `MBR002` — неверный метод handler

- Где исправлять: сам application handler, до компиляции registry.

```diff
 final class RebuildReportHandler
 {
     #[Handler]
-    private static function handle(RebuildReport $command): void {}
+    public function handle(RebuildReport $command): void {}
 }
```

- Проверка: пересоберите artifact и убедитесь, что `MBR002` исчез.

### `MBR003` — неверное число параметров

- Где исправлять: signature метода application handler.

```diff
 #[Handler]
-public function __invoke(): void {}
+public function __invoke(RebuildReport $command, TenantContext $context): void {}
```

Второй параметр можно удалить, если custom context не нужен; третий параметр недопустим.
- Проверка: `registry:check` должен скомпилировать binding.

### `MBR004` — первый параметр не message

- Где исправлять: DTO сообщения и первый параметр handler.

```diff
 #[Handler]
-public function __invoke(string $command): void {}
+public function __invoke(RebuildReport $command): void {}
```

```php
#[MessageName('reports.rebuild')]
final readonly class RebuildReport implements Command
{
    public function __construct(public string $reportId) {}
}
```

- Проверка: класс message autoloadable и реализует ровно одну роль.

### `MBR005` — второй параметр не context

- Где исправлять: второй параметр handler; custom context и его factory принадлежат application-коду.

```diff
 #[Handler]
-public function __invoke(RebuildReport $command, stdClass $context): void {}
+public function __invoke(RebuildReport $command, TenantContext $context): void {}
```

```php
interface TenantContext extends MessageContext
{
    public function tenant(): string;
}
```

- Проверка: в compiled binding указан ожидаемый context class.

### `MBR006` — нет точной context factory

- Где исправлять: application composition root, где создаётся `RegistryCompiler`.
  Factory должна быть зарегистрирована **до** компиляции registry; тот же resolver
  затем передаётся runtime, который создаёт context перед вызовом handler.

```php
// Неправильно: handler принимает TenantContext, но compiler знает только base context.
$contexts = new MessageContextFactories();
$compiler = new RegistryCompiler($contexts);
```

```php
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

// Исправление: bootstrap/message-bus.php или аналогичный composition root приложения.
$contexts = new MessageContextFactories([
    TenantContext::class => new TenantContextFactory(),
]);

$compiler = new RegistryCompiler($contexts);
$registry = $compiler->compile($classSource)->requireRegistry();

// Один PostgresRuntime передаёт тот же resolver synchronous bus и worker:
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlerServices,
    policies: $policies,
    profiles: $profiles,
    contextFactories: $contexts,
);
```

- Проверка: выполните `$contexts->factory(TenantContext::class)`, затем
  `registry:check`; полный production-пример находится в
  [руководстве по custom context](custom-context.md).

### `MBR007` — durable handler не возвращает `void`

- Где исправлять: return type durable Command/Event handler.

```diff
 #[Handler]
-public function __invoke(RebuildReport $command) { $this->reports->rebuild($command->reportId); }
+public function __invoke(RebuildReport $command): void { $this->reports->rebuild($command->reportId); }
```

- Проверка: пересоберите artifact; durable result не должен появляться в dispatch contract.

### `MBR008` — нет result type

- Где исправлять: return type synchronous Query/Request handler.

```diff
 #[Handler]
-public function __invoke(FindReport $query) { return $this->reports->find($query->id); }
+public function __invoke(FindReport $query): ReportView { return $this->reports->find($query->id); }
```

- Проверка: declared result совпадает с `Query<ReportView>` или `Request<ReportView>`.

### `MBR009` — Query объявлен как `void`

- Где исправлять: Query handler и его фактический return.

```diff
 #[Handler]
-public function __invoke(FindReport $query): void { $this->reports->find($query->id); }
+public function __invoke(FindReport $query): ReportView { return $this->reports->find($query->id); }
```

- Проверка: минимальный synchronous dispatch возвращает ожидаемый объект.

### `MBR010` — Event без subscription identity

- Где исправлять: `#[Handler]` каждого application Event subscriber.

```diff
-#[Handler]
+#[Handler(subscriptionId: 'reports.notify')]
 public function __invoke(ReportBuilt $event): void {}
```

- Проверка: artifact содержит стабильный subscription target.

### `MBR011` — `subscriptionId` у не-Event

- Где исправлять: атрибут Command/Query/Request handler.

```diff
-#[Handler(subscriptionId: 'reports.build')]
+#[Handler(bindingId: 'reports.build')]
 public function __invoke(RebuildReport $command): void {}
```

Если отдельный target ID не нужен, используйте просто `#[Handler]`.
- Проверка: роль binding и тип identity совпадают.

### `MBR012` — нет единственного durable name

- Где исправлять: durable Command/Event DTO.

```diff
-final readonly class RebuildReport implements Command {}
+#[MessageName('reports.rebuild')]
+final readonly class RebuildReport implements Command {}
```

- Проверка: codec registry содержит ровно один стабильный wire name.

### `MBR013` — несколько ролей message

- Где исправлять: declaration message DTO; разные намерения становятся разными классами.

```diff
-final readonly class ReportMessage implements Command, Event {}
+#[MessageName('reports.rebuild')]
+final readonly class RebuildReport implements Command {}
+
+#[MessageName('reports.built')]
+final readonly class ReportBuilt implements Event {}
```

- Проверка: каждый message class реализует ровно одну роль.

### `MBR014` — нет единственного handler

- Где исправлять: handler declarations и список production roots/class source.

```diff
 final class RebuildReportHandler
 {
     #[Handler]
     public function __invoke(RebuildReport $command): void {}
 }
-final class DuplicateRebuildReportHandler
-{
-    #[Handler]
-    public function __invoke(RebuildReport $command): void {}
-}
```

Затем убедитесь, что единственный класс входит в `$classSource`, переданный `RegistryCompiler::compile()`.
- Проверка: `registry:check` показывает ровно один binding для Query/Request/Command.

### `MBR015` — duplicate target identity

- Где исправлять: атрибуты двух Event subscribers.

```diff
 #[Handler(subscriptionId: 'reports.notify')]
 public function email(ReportBuilt $event): void {}
-#[Handler(subscriptionId: 'reports.notify')]
+#[Handler(subscriptionId: 'reports.audit')]
 public function audit(ReportBuilt $event): void {}
```

- Проверка: target IDs в artifact уникальны.

### `MBR016` — duplicate durable decoder identity

- Где исправлять: `#[MessageName]` нового durable DTO и release migration plan.

```diff
 #[MessageName('reports.rebuild')]
 final readonly class RebuildReport implements Command {}

-#[MessageName('reports.rebuild')]
+#[MessageName('reports.rebuild-v2')]
 final readonly class RebuildReportV2 implements Command {}
```

Если `reports.rebuild` должен перейти к V2, сначала migrate/drain retained payload и только затем меняйте owner.
- Проверка: старые payload декодируются прежним классом, registry компилируется без `MBR016`.

### `MBR017` — неверный handler ID

- Где исправлять: аргумент `bindingId` или `subscriptionId` в `#[Handler]`.

```diff
-#[Handler(bindingId: 'X')]
+#[Handler(bindingId: 'reports.rebuild')]
```

- Проверка: constructor атрибута и `registry:check` проходят.

### `MBR018` — optional или variadic параметр

- Где исправлять: signature handler.

```diff
 #[Handler]
-public function __invoke(RebuildReport $command, ?TenantContext $context = null): void {}
+public function __invoke(RebuildReport $command, TenantContext $context): void {}
```

- Проверка: compiled signature содержит только required non-variadic параметры.

### `MBR019` — message нельзя создать

- Где исправлять: первый parameter handler и message model.

```diff
 #[Handler]
-public function __invoke(AbstractReportCommand $command): void {}
+public function __invoke(RebuildReport $command): void {}
```

- Проверка: codec может создать exact message class.

### `MBR020` — неверный wire name

- Где исправлять: `#[MessageName]` durable DTO до появления retained payload с новым identity.

```diff
-#[MessageName('Reports/Rebuild')]
+#[MessageName('reports.rebuild')]
 final readonly class RebuildReport implements Command {}
```

- Проверка: name проходит grammar и старые payload остаются читаемыми.

### `MBR021` — нет class-map generator

- Где исправлять: `composer.json`/Docker build stage, в которой вызывается registry compilation.

```diff
 "require": {
     "php": "^8.3",
+    "composer/class-map-generator": "^1.8",
     "romanfedorskij/message-bus": "^7.0"
 }
```

Если artifact собирается до `composer install --no-dev`, dependency может быть build-only; если после — она должна присутствовать в этой production stage.
- Проверка: запустите production-equivalent registry build.

### `MBR022` — неверный `composer.json`

- Где исправлять: build composition, где выбирается root `composer.json`.

```diff
-$source = ComposerDirectoryClassSource::fromComposerJson('/app/composer-prod.json');
+$source = ComposerDirectoryClassSource::fromComposerJson('/app/composer.json');
 $registry = (new RegistryCompiler())->compile($source)->requireRegistry();
```

- Проверка: source читает именно указанный файл, затем проходит `registry:check`.

### `MBR023` — сломан production autoload

- Где исправлять: production `autoload` в root `composer.json`.

```diff
 "autoload": {
     "psr-4": {
-        "App\\": "missing/"
+        "App\\": "src/"
     }
 }
```

- Проверка: `composer dump-autoload --optimize --strict-psr`.

### `MBR024` — scan/parser failure

- Где исправлять: файл из `source_path` или permissions production scan root.

```diff
 final class RebuildReportHandler
 {
     #[Handler]
-    public function __invoke(RebuildReport $command): void {
+    public function __invoke(RebuildReport $command): void {}
 }
```

Для I/O failure исправьте права на указанный root, а не добавляйте catch вокруг compiler.
- Проверка: повторный bounded scan завершается без исключения.

### `MBR025` — duplicate FQCN

- Где исправлять: duplicate source files либо `exclude-from-classmap`.

```text
- src/Report/Handler.php        -> final class App\Report\Handler
- legacy/Report/Handler.php     -> final class App\Report\Handler
+ src/Report/Handler.php        -> final class App\Report\Handler
```

Либо исключите `legacy/` из production classmap, если он не является частью приложения.
- Проверка: optimized Composer classmap содержит один файл на FQCN.

### `MBR026` — PSR-4 path mismatch

- Где исправлять: physical path или namespace/class declaration.

```text
- src/Reports/Wrong.php: namespace App\Report; final class Handler {}
+ src/Report/Handler.php: namespace App\Report; final class Handler {}
```

- Проверка: strict PSR autoload и registry build проходят на case-sensitive filesystem.

### `MBR027` — collision регистра пути

- Где исправлять: имена каталогов/файлов в Git и все references.

```text
- src/report/RebuildReport.php
- src/Report/RebuildReportHandler.php
+ src/Report/RebuildReport.php
+ src/Report/RebuildReportHandler.php
```

- Проверка: выполните discovery на case-sensitive filesystem.

### `MBR028` — пустой discovery result

- Где исправлять: construction `ComposerDirectoryClassSource` в build bootstrap.

```diff
 $source = new ComposerDirectoryClassSource(
-    directories: [__DIR__ . '/empty'],
-    namespacePrefixes: ['App\\Messages\\'],
+    directories: [__DIR__ . '/../src'],
+    namespacePrefixes: ['App\\'],
 );
```

- Проверка: ожидайте нужное число bindings или единственный явно принятый warning.

### `MBR029` — `bindingId` у неверной роли

- Где исправлять: атрибут handler роли Query/Request/Event.

```diff
-#[Handler(bindingId: 'reports.view')]
+#[Handler]
 public function __invoke(FindReport $query): ReportView {}
```

Для Event используйте `#[Handler(subscriptionId: 'reports.audit')]`.
- Проверка: artifact отражает identity, допустимую для роли.

### `MBR030` — неверный local middleware

- Где исправлять: middleware class, `#[Handler]` и application service resolver/container.

```diff
-#[Handler(middleware: [stdClass::class])]
+#[Handler(middleware: [AuditMiddleware::class])]
 public function __invoke(RebuildReport $command): void {}
```

```php
final readonly class AuditMiddleware implements HandlerMiddleware
{
    public function __construct(private AuditLog $audit) {}

    public function process(object $message, MessageContext $context, NextHandler $next): mixed
    {
        $this->audit->record($message);
        return $next->handle();
    }
}

// В том же application service scope, который разрешает handlers:
$container->set(AuditMiddleware::class, new AuditMiddleware($audit));
```

- Проверка: resolve middleware через production container и пересоберите registry.

### `MBR031` — ошибка bridge Class Discovery

- Где исправлять: build composition registry и её explicit source Class Discovery.

```diff
 use Wolfcharaa\ClassDiscovery\ComposerJsonSource;
 use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\ClassDiscoveryRegistrySource;

 $source = new ClassDiscoveryRegistrySource(new ComposerJsonSource(
-    '/wrong/application/composer.json',
+    __DIR__ . '/composer.json',
 ));
```

- Проверка: скомпилируйте registry и запустите `registry:check`; при повторной ошибке изучите защищённый `DiscoveryFailed` через `getPrevious()`, не выводя его вложенное сообщение наружу.

## Runtime composition (`MBC`)

### `MBC001` — route у synchronous target

- Где исправлять: application composition root после загрузки registry, до создания bus/runtime.

```diff
 $routes = new DeliveryRoutes([
-    FindReport::class => new DeliveryRoute(ProfileId::Default, PolicyId::Reliable),
 ]);
+// Предпочтительно: библиотека сама извлекает только допустимые durable routes.
+$routes = DeliveryRoutes::fromRegistry($registry);
```

- Проверка: composition preflight проходит без unused route.

### `MBC002` — Command отсутствует в overridden routes

- Где исправлять: overridden route map в composition root.

```diff
-$routes = new DeliveryRoutes([]);
+$routes = DeliveryRoutes::fromRegistry($registry);
```

Если override обязателен, ключом должен быть exact `bindingId` Command и значением — его `DeliveryRoute`.
- Проверка: `doctor` видит полный durable plan.

### `MBC004` — policy не зарегистрирована

- Где исправлять: immutable policy catalog рядом с `PostgresRuntime::create()`.

```diff
-$policies = new DeliveryPolicies([]);
+$policies = new DeliveryPolicies([
+    new DeliveryPolicy(PolicyId::Reliable, maxAttempts: 5, retryDelaySeconds: 30),
+]);

 $runtime = PostgresRuntime::create(
     pdo: $pdo,
     registry: $registry,
     handlers: $handlerServices,
     policies: $policies,
     profiles: $profiles,
 );
```

- Проверка: registry rule разрешает policy reference.

### `MBC005` — idempotency без atomic boundary

- Где исправлять: composition root durable runtime; boundary должен владеть той же transaction, что и защищаемый effect.

```diff
 $policy = new DeliveryPolicy(PolicyId::Reliable, idempotent: true);
 $policies = new DeliveryPolicies([$policy]);
-$runtime = PostgresRuntime::create(
-    pdo: $pdo,
-    registry: $registry,
-    handlers: $handlerServices,
-    policies: $policies,
-    profiles: $profiles,
-    idempotency: null,
-);
+$idempotency = new IdempotencyRuntime(
+    new IdempotencyIdentityResolvers([
+        new TargetIdempotencyResolver('reports.rebuild', new RebuildReportIdentity()),
+    ]),
+    new PostgresAtomicIdempotencyBoundary($pdo),
+);
+$runtime = PostgresRuntime::create(
+    pdo: $pdo,
+    registry: $registry,
+    handlers: $handlerServices,
+    policies: $policies,
+    profiles: $profiles,
+    idempotency: $idempotency,
+);
```

- Проверка: `doctor` подтверждает boundary до запуска worker.

### `MBC006` — lost retry без idempotency

- Где исправлять: declaration `DeliveryPolicy` в composition root.

```diff
 $policy = new DeliveryPolicy(
     PolicyId::Reliable,
-    idempotent: false,
-    retryLostAttempts: true,
+    idempotent: true,
+    retryLostAttempts: true,
 );
```

После включения обязательно добавьте exact resolver и atomic boundary, как в `MBC005`.
Новый `DeliveryPolicy` отклоняет неправильную комбинацию сразу; `MBC006`
дополнительно защищает загруженную/legacy configuration на preflight.
- Проверка: policy preflight проходит.

### `MBC007` — resolver ссылается на stale target

- Где исправлять: `IdempotencyIdentityResolvers` в composition root.

```diff
 $identities = new IdempotencyIdentityResolvers([
-    new TargetIdempotencyResolver('reports.old-handler', new RebuildReportIdentity()),
+    new TargetIdempotencyResolver('reports.rebuild', new RebuildReportIdentity()),
 ]);
```

Строка должна совпадать с exact compiled `bindingId`, а не с приблизительным именем класса.
- Проверка: каждый resolver target существует в artifact.

### `MBC008` — у idempotent target нет resolver

- Где исправлять: resolver catalog, передаваемый в `IdempotencyRuntime`.

```diff
 $identities = new IdempotencyIdentityResolvers([
     new TargetIdempotencyResolver('reports.email', new EmailIdentity()),
+    new TargetIdempotencyResolver('reports.rebuild', new RebuildReportIdentity()),
 ]);
```

- Проверка: одна business identity стабильно вычисляется для повторного intent.

### `MBC009` — Command без `#[Delivery]`

- Где исправлять: тот же Command method, где находится `#[Handler]`.

```diff
 #[Handler(bindingId: 'reports.rebuild')]
+#[Delivery(ProfileId::Default, PolicyId::Reliable)]
 public function __invoke(RebuildReport $command): void {}
```

- Проверка: пересобранный binding содержит durable route.

### `MBC010` — несколько `#[Delivery]`

- Где исправлять: repeatable attributes на одном handler method.

```diff
 #[Handler(bindingId: 'reports.rebuild')]
 #[Delivery(ProfileId::Default, PolicyId::Reliable)]
-#[Delivery(ProfileId::Heavy, PolicyId::Reliable)]
 public function __invoke(RebuildReport $command): void {}
```

- Проверка: artifact содержит один compiled route на binding.

### `MBC011` — `#[Delivery]` у Query/Request

- Где исправлять: Query/Request handler declaration и затем generated artifact.

```diff
 #[Handler]
-#[Delivery(ProfileId::Default, PolicyId::Reliable)]
 public function __invoke(FindReport $query): ReportView {}
```

- Проверка: перестройте artifact, не переиспользуйте старую копию.

### `MBC012` — неверные route enum arguments

- Где исправлять: application enum declarations и arguments `#[Delivery]`.

```php
// Неправильно: строки не реализуют typed IDs.
#[Delivery('default', 'reliable')]
public function __invoke(RebuildReport $command): void {}
```

```php
enum ProfileId: string implements WorkerProfileId { case Default = 'default'; }
enum PolicyId: string implements DeliveryPolicyId { case Reliable = 'reliable'; }

#[Handler(bindingId: 'reports.rebuild')]
#[Delivery(ProfileId::Default, PolicyId::Reliable)]
public function __invoke(RebuildReport $command): void {}
```

- Проверка: constructors `Delivery`/`DeliveryRoute` и registry compilation проходят.

### `MBC013` — profile не зарегистрирован

- Где исправлять: worker topology в composition root до `PostgresRuntime::create()`.

```diff
 $profiles = new WorkerProfiles([
     new WorkerProfile(ProfileId::Default),
+    new WorkerProfile(ProfileId::Heavy, parallelism: 4),
 ]);
```

- Проверка: `doctor` подтверждает соответствующий worker pool.

## Runtime failures (`MBD`)

### `MBD001` — synchronous dispatch failed

- Где исправлять: caller boundary вокруг synchronous `MessageBus::dispatch()` и фактически упавший handler/middleware/DI service.

```diff
 try {
     $view = $bus->dispatch(new FindReport($id));
 } catch (Throwable $failure) {
-    throw new RuntimeException('dispatch failed');
+    $logger->error('Report query failed', ['exception' => $failure]);
+    throw $failure; // либо оберните с previous: $failure
 }
```

- Проверка: тот же dispatch возвращает ожидаемый result без `dispatch_failed`.

### `MBD101` — payload decode failed

- Где исправлять: codec registry/upcaster chain в новом build до запуска worker.

```diff
 $v2Codec = new JsonMessageCodec(RebuildReport::class);
 $codecs = new MessageCodecs(
     [RebuildReport::class => $v2Codec],
     ['reports.rebuild' => [
-        2 => $v2Codec,
+        1 => new UpcastingJsonMessageCodec(
+            RebuildReport::class,
+            [new RebuildReportV1ToV2()],
+        ),
+        2 => $v2Codec,
     ]],
 );
```

```php
final readonly class RebuildReportV1ToV2 implements MessageUpcaster
{
    public function upcast(array $payload): array
    {
        $payload['requestedBy'] ??= 'legacy';
        return $payload;
    }
}
```

Upcaster обязан преобразовать старый payload в текущий DTO; если это невозможно, остановите consumer и выполните явный drain/migration.
- Проверка: retained bytes декодируются новым build до запуска handler.

### `MBD102` — target resolution failed

- Где исправлять: release artifact selection и handler identity; не подменяйте target во время retry.

```diff
-$artifact = (new RegistryArtifactStore())->load('/app/registry-next.json');
+$artifact = (new RegistryArtifactStore())->load(
+    '/app/registry-release-2026-11-30.json',
+    expectedApplicationBuildId: 'release-2026-11-30',
+);
```

Верните build, содержащий retained target, либо завершите контролируемую migration/drain до удаления handler.
- Проверка: `doctor` разрешает target в ожидаемом build fingerprint.

### `MBD103` — context creation failed

- Где исправлять: factory registration в composition root; эта ошибка возникает после claim, но до handler.

```diff
 $contexts = new MessageContextFactories([
-    TenantContext::class => new TenantContextFactory(new MissingTenantProvider()),
+    TenantContext::class => new TenantContextFactory($container->get(TenantProvider::class)),
 ]);
+$runtime = PostgresRuntime::create(
+    pdo: $pdo,
+    registry: $registry,
+    handlers: $handlerServices,
+    policies: $policies,
+    profiles: $profiles,
+    contextFactories: $contexts,
+);
```

Используйте полный способ wiring из примера `MBR006`; не ловите и не заменяйте exception внутри factory.
- Проверка: production composition создаёт context для reported binding.

### `MBD104` — handler resolution failed

- Где исправлять: `HandlerServiceResolver`/DI scope, передаваемый bus и worker runtime.

```diff
 $handlers = new HandlerServices([
-    // RebuildReportHandler отсутствует
+    RebuildReportHandler::class => new RebuildReportHandler($reports),
+    AuditMiddleware::class => new AuditMiddleware($audit),
 ]);
```

Для container adapter его `get()` должен вернуть exact object и сохранить исходное container exception.
- Проверка: resolve target через production container и запустите `doctor`.

### `MBD105` — handler execution failed

- Где исправлять: application handler, external adapter и назначенная delivery policy.

```diff
 public function __invoke(RebuildReport $command): void
 {
-    $this->storage->write($command->reportId);
-    $this->mailer->send($command->reportId); // повтор может отправить письмо дважды
+    $this->reports->rebuildOnce($command->reportId); // stable business identity
+    $this->outbox->enqueueReportReady($command->reportId); // commit вместе с domain effect
 }
```

- Проверка: сценарий с той же identity даёт один ожидаемый committed result.

### `MBD106` — idempotency boundary failed

- Где исправлять: `IdempotencyIdentityResolver` и atomic boundary в durable composition.

```php
public function resolve(Message $message, string $targetId): IdempotencyIdentity
{
    if (!$message instanceof RebuildReport) {
        throw new InvalidArgumentException('Expected RebuildReport.');
    }

    // Неправильно: new IdempotencyKey(bin2hex(random_bytes(16))) меняется при каждом retry.
    $intent = json_encode(['report_id' => $message->reportId], JSON_THROW_ON_ERROR);

    return new IdempotencyIdentity(
        $targetId,
        new IdempotencyKey($message->reportId),
        new IntentFingerprint('sha256', 1, hash('sha256', $intent)),
    );
}
```

Подключите resolver и `PostgresAtomicIdempotencyBoundary($pdo)` как в `MBC005`.
- Проверка: повтор одного intent создаёт один committed result.

### `MBD107` — classifier itself failed

- Где исправлять: application implementation `FailureClassifier`, переданная в runtime.

```diff
 public function classify(Throwable $failure): ?FailureCategory
 {
-    throw new LogicException('unknown failure');
+    return match (true) {
+        $failure instanceof ValidationException => FailureCategory::Terminal,
+        $failure instanceof TemporaryNetworkFailure => FailureCategory::Retryable,
+        default => null,
+    };
 }
```

- Проверка: classifier детерминированно обрабатывает preserved primary failure.

### `MBD108` — settlement failed

- Где исправлять: PostgreSQL deploy/runtime health и operator recovery path, не handler catch.

```diff
-// Слепой replay сразу после settlement exception.
-$deliveries->replay($deliveryId, $policy, $actor);
+$schema = new PostgresSchemaManager($pdo, 'message_bus');
+$schema->validate();
+$status = $deliveries->status($deliveryId);
+// Replay разрешается только после разбора authoritative status/outcome_unknown.
```

- Проверка: backend показывает одно authoritative settled или recoverable состояние.

### `MBD109` — worker fork failed

- Где исправлять: worker image/process bootstrap до создания `PcntlWorkerSupervisor`.

```php
if (!extension_loaded('pcntl') || !function_exists('pcntl_fork')) {
    throw new RuntimeException('Worker image requires ext-pcntl before supervisor startup.');
}

$supervisor = new PcntlWorkerSupervisor(
    $workerRuntime,
    $childExecutionFactory,
    buildId: $applicationBuildId,
    registryHash: $registry->fingerprint,
);
```

Не эмулируйте успешный fork при `-1`; исправьте image, ulimit/cgroup capacity или permissions.
- Проверка: child process достигает нужного worker profile.

### `MBD110` — lease ownership lost

- Где исправлять: worker scheduling/recovery composition; application не должна вручную settle старый claim.

```diff
-// Старый process повторно использует сохранённый ClaimedDelivery после lost lease.
-$worker->execute($staleClaim);
+$report = $deliveryMaintenance->recoverExpired(limit: 100);
+// Новый worker получает новый fenced claim через обычный runOnce()/claim path.
```

- Проверка: только текущий owner может завершить attempt.

### `MBD111` — delivery acceptance failed

- Где исправлять: producer boundary вокруг durable `dispatch()` и backend reconciliation.

```diff
 try {
     $receipt = $bus->dispatch($command);
 } catch (CommandNotAccepted $failure) {
-    $bus->dispatch($command); // outcome первого accept неизвестен
+    $logger->critical('Delivery acceptance is unknown', [
+        'message_id' => $failure->messageId?->value,
+        'target_id' => $failure->targetId,
+        'exception' => $failure,
+    ]);
+    throw $failure; // оператор сначала проверяет backend по identity
 }
```

- Проверка: retry допустим только после доказательства, что delivery ещё не принята.

## Operator CLI (`MBCLI`)

### `MBCLI001` — invalid input

- Где исправлять: аргументы operator command; library mutation ещё не началась.

```diff
-vendor/bin/message-bus delivery:status --delivery-id=bad
+vendor/bin/message-bus delivery:status --delivery-id=delivery:01JREPORT42
```

Сначала выполните `vendor/bin/message-bus delivery:status --help`, если grammar конкретной команды неизвестна.
- Проверка: команда возвращает documented success exit code.

### `MBCLI002` — state conflict

- Где исправлять: operator flow между чтением status и mutation.

```bash
# Неправильно: повторять старую mutation вслепую.
vendor/bin/message-bus delivery:replay \
  --delivery-id="$DELIVERY_ID" --policy=manual \
  --actor=operator --reason='approved replay'

# Исправление: сначала перечитать актуальное состояние.
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID" --format=json
# Replay выполнять только если current state допускает этот переход.
```

- Проверка: mutation применяется к актуальному state без обхода guard.

### `MBCLI003` — backend failure

- Где исправлять: deploy schema/credentials/backend health, названные полями `stage` и `subject`.

```bash
# Неправильно: loop повторяет ту же backend failure.
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID"

# Исправление: безопасный preflight перед повтором исходной команды.
vendor/bin/message-bus schema:validate --format=json
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID" --format=json
```

- Проверка: сначала выполните read-only preflight, затем исходную команду.

### `MBCLI004` — unexpected host failure

- Где исправлять: host `MESSAGE_BUS_BOOTSTRAP`, DI adapter или application exception handler.

```php
// Неправильно: bootstrap печатает exception и одновременно бросает его снова.
try {
    return require __DIR__ . '/message-bus-container.php';
} catch (Throwable $failure) {
    fwrite(STDERR, (string) $failure); // создаёт дублирующий raw render
    throw $failure;
}

// Исправление: bootstrap только строит composition; supported CLI один раз форматирует failure.
return require __DIR__ . '/message-bus-container.php';
```

По `exception_type` найдите protected log и отдельно воспроизведите failing adapter через public API.
- Проверка: isolated supported path работает либо даёт воспроизводимый library contract violation.

После исправления используйте общий порядок из
[руководства по устранению диагностик](troubleshooting-diagnostics.md): сначала
минимальная проверка границы, затем registry/doctor preflight и только после
этого повтор операции согласно `retry_guidance`.
