---
doc_id: guides.diagnostic-examples
contract_revision: 3
---

# Diagnostic correction examples

<a href="../../ru/guides/diagnostic-examples.md">Русская версия</a>

This page shows incorrect PHP/configuration/command input, the direct
correction, its wiring location, and a verification step for every one of the
59 stable MessageBus codes. Each example names its lifecycle phase: declaration,
build, application composition root, runtime, or operator flow. Fragments
labelled as composition use application-owned names (`$pdo`, `$container`, enum
cases) but lead to a real public library constructor or factory.

The diagnostic itself already carries safe `owner`, `cause`, `remediation`,
`verification`, and `retry_guidance` fields. This catalog is a visual before/after
companion, not a decoder for an opaque message. See the
[diagnostics reference](../reference/diagnostics.md) for exact fields and conditions.

## Registry (`MBR`)

### `MBR001` — class cannot be loaded

- Change location: production `composer.json` and the build code that creates `RegistryClassSource`, before `RegistryCompiler::compile()`.
- Incorrect/corrected code:

```diff
-"autoload": {"psr-4": {"App\\": "missing-src/"}}
+"autoload": {"psr-4": {"App\\": "src/"}}
```

```php
// Application build/composition root after correcting autoload.
$source = new ExplicitClassSource([App\Report\RebuildReportHandler::class]);
$registry = (new RegistryCompiler())->compile($source)->requireRegistry();
```

- Verify: run `composer dump-autoload --optimize --strict-psr`, then `registry:check`.

### `MBR002` — invalid handler method

- Change location: the application handler itself, before registry compilation.

```diff
 final class RebuildReportHandler
 {
     #[Handler]
-    private static function handle(RebuildReport $command): void {}
+    public function handle(RebuildReport $command): void {}
 }
```

- Verify: rebuild the artifact and require `MBR002` to disappear.

### `MBR003` — invalid parameter count

- Change location: the application handler method signature.

```diff
 #[Handler]
-public function __invoke(): void {}
+public function __invoke(RebuildReport $command, TenantContext $context): void {}
```

The second parameter may be removed when no custom context is needed; a third parameter is invalid.
- Verify: `registry:check` compiles the binding.

### `MBR004` — first parameter is not a message

- Change location: the message DTO and first handler parameter.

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

- Verify: the message is autoloadable and implements exactly one role.

### `MBR005` — second parameter is not a context

- Change location: the handler's second parameter; the custom context and factory belong to application code.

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

- Verify: the compiled binding names the intended context class.

### `MBR006` — exact context factory is missing

- Change location: the application composition root where `RegistryCompiler`
  is created. Register the factory **before** registry compilation; pass the
  same resolver to the runtime that creates the context before handler invocation.

```php
// Incorrect: the handler accepts TenantContext, but the compiler only knows the base context.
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

// Corrected bootstrap/message-bus.php or equivalent application composition root.
$contexts = new MessageContextFactories([
    TenantContext::class => new TenantContextFactory(),
]);

$compiler = new RegistryCompiler($contexts);
$registry = $compiler->compile($classSource)->requireRegistry();

// One PostgresRuntime passes the same resolver to the synchronous bus and worker.
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlerServices,
    policies: $policies,
    profiles: $profiles,
    contextFactories: $contexts,
);
```

- Verify: call `$contexts->factory(TenantContext::class)`, then run
  `registry:check`; see the complete [custom context guide](custom-context.md).

### `MBR007` — durable handler does not return `void`

- Change location: the return type of the durable Command/Event handler.

```diff
 #[Handler]
-public function __invoke(RebuildReport $command) { $this->reports->rebuild($command->reportId); }
+public function __invoke(RebuildReport $command): void { $this->reports->rebuild($command->reportId); }
```

- Verify: rebuild the artifact; a durable result must not enter the dispatch contract.

### `MBR008` — result type is missing

- Change location: the return type of the synchronous Query/Request handler.

```diff
 #[Handler]
-public function __invoke(FindReport $query) { return $this->reports->find($query->id); }
+public function __invoke(FindReport $query): ReportView { return $this->reports->find($query->id); }
```

- Verify: the declared result matches `Query<ReportView>` or `Request<ReportView>`.

### `MBR009` — Query declares `void`

- Change location: the Query handler and its actual return statement.

```diff
 #[Handler]
-public function __invoke(FindReport $query): void { $this->reports->find($query->id); }
+public function __invoke(FindReport $query): ReportView { return $this->reports->find($query->id); }
```

- Verify: a minimal synchronous dispatch returns the expected value.

### `MBR010` — Event lacks subscription identity

- Change location: `#[Handler]` on each application Event subscriber.

```diff
-#[Handler]
+#[Handler(subscriptionId: 'reports.notify')]
 public function __invoke(ReportBuilt $event): void {}
```

- Verify: the artifact contains the stable subscription target.

### `MBR011` — `subscriptionId` belongs to a non-Event

- Change location: the Command/Query/Request handler attribute.

```diff
-#[Handler(subscriptionId: 'reports.build')]
+#[Handler(bindingId: 'reports.build')]
 public function __invoke(RebuildReport $command): void {}
```

Use plain `#[Handler]` when a separate Command target ID is unnecessary; Query/Request use neither ID.
- Verify: the binding role and identity kind agree.

### `MBR012` — durable name is not singular

- Change location: the durable Command/Event DTO.

```diff
-final readonly class RebuildReport implements Command {}
+#[MessageName('reports.rebuild')]
+final readonly class RebuildReport implements Command {}
```

- Verify: the codec registry contains one stable wire name.

### `MBR013` — message has multiple roles

- Change location: the message DTO declaration; different intents become different classes.

```diff
-final readonly class ReportMessage implements Command, Event {}
+#[MessageName('reports.rebuild')]
+final readonly class RebuildReport implements Command {}
+
+#[MessageName('reports.built')]
+final readonly class ReportBuilt implements Event {}
```

- Verify: every message class implements exactly one role.

### `MBR014` — handler cardinality is not one

- Change location: handler declarations and the production roots/class source.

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

Then ensure that the one retained class belongs to the `$classSource` passed to `RegistryCompiler::compile()`.
- Verify: `registry:check` reports one binding for each Query, Request, or Command.

### `MBR015` — duplicate target identity

- Change location: attributes on the two Event subscribers.

```diff
 #[Handler(subscriptionId: 'reports.notify')]
 public function email(ReportBuilt $event): void {}
-#[Handler(subscriptionId: 'reports.notify')]
+#[Handler(subscriptionId: 'reports.audit')]
 public function audit(ReportBuilt $event): void {}
```

- Verify: target IDs in the artifact are unique.

### `MBR016` — duplicate durable decoder identity

- Change location: `#[MessageName]` on the new durable DTO and the release migration plan.

```diff
 #[MessageName('reports.rebuild')]
 final readonly class RebuildReport implements Command {}

-#[MessageName('reports.rebuild')]
+#[MessageName('reports.rebuild-v2')]
 final readonly class RebuildReportV2 implements Command {}
```

If V2 must own `reports.rebuild`, migrate or drain retained payloads before moving ownership.
- Verify: old payloads decode through the original class and `MBR016` is absent.

### `MBR017` — invalid handler ID

- Change location: the `bindingId` or `subscriptionId` argument in `#[Handler]`.

```diff
-#[Handler(bindingId: 'X')]
+#[Handler(bindingId: 'reports.rebuild')]
```

- Verify: the attribute constructor and `registry:check` both pass.

### `MBR018` — optional or variadic parameter

- Change location: the handler signature.

```diff
 #[Handler]
-public function __invoke(RebuildReport $command, ?TenantContext $context = null): void {}
+public function __invoke(RebuildReport $command, TenantContext $context): void {}
```

- Verify: the compiled signature has required, non-variadic parameters only.

### `MBR019` — message cannot be instantiated

- Change location: the handler's first parameter and message model.

```diff
 #[Handler]
-public function __invoke(AbstractReportCommand $command): void {}
+public function __invoke(RebuildReport $command): void {}
```

- Verify: the codec can create the exact message class.

### `MBR020` — invalid wire name

- Change location: `#[MessageName]` on the durable DTO before retained payloads use the new identity.

```diff
-#[MessageName('Reports/Rebuild')]
+#[MessageName('reports.rebuild')]
 final readonly class RebuildReport implements Command {}
```

- Verify: the name passes grammar and old payloads remain readable.

### `MBR021` — class-map generator is unavailable

- Change location: `composer.json`/Docker build stage where registry compilation runs.

```diff
 "require": {
     "php": "^8.3",
+    "composer/class-map-generator": "^1.8",
     "romanfedorskij/message-bus": "^7.0"
 }
```

The dependency may be build-only when the artifact is created before `composer install --no-dev`; otherwise it must exist in that production stage.
- Verify: run the production-equivalent registry build.

### `MBR022` — invalid `composer.json`

- Change location: build composition that selects the root `composer.json`.

```diff
-$source = ComposerDirectoryClassSource::fromComposerJson('/app/composer-prod.json');
+$source = ComposerDirectoryClassSource::fromComposerJson('/app/composer.json');
 $registry = (new RegistryCompiler())->compile($source)->requireRegistry();
```

- Verify: the source reads that exact file and `registry:check` passes.

### `MBR023` — broken production autoload

- Change location: production `autoload` in the root `composer.json`.

```diff
 "autoload": {
     "psr-4": {
-        "App\\": "missing/"
+        "App\\": "src/"
     }
 }
```

- Verify: run `composer dump-autoload --optimize --strict-psr`.

### `MBR024` — scan or parser failure

- Change location: the file named by `source_path` or permissions on the production scan root.

```diff
 final class RebuildReportHandler
 {
     #[Handler]
-    public function __invoke(RebuildReport $command): void {
+    public function __invoke(RebuildReport $command): void {}
 }
```

For I/O failure, repair the root permissions instead of adding a catch around the compiler.
- Verify: the repeated bounded scan completes without an exception.

### `MBR025` — duplicate FQCN

- Change location: duplicate source files or `exclude-from-classmap`.

```text
- src/Report/Handler.php        -> final class App\Report\Handler
- legacy/Report/Handler.php     -> final class App\Report\Handler
+ src/Report/Handler.php        -> final class App\Report\Handler
```

Alternatively exclude `legacy/` from production classmap when it is not application code.
- Verify: the optimized Composer classmap has one file per FQCN.

### `MBR026` — PSR-4 path mismatch

- Change location: the physical path or namespace/class declaration.

```text
- src/Reports/Wrong.php: namespace App\Report; final class Handler {}
+ src/Report/Handler.php: namespace App\Report; final class Handler {}
```

- Verify: strict PSR autoload and registry build pass on a case-sensitive filesystem.

### `MBR027` — path case collision

- Change location: Git directory/file names and all references.

```text
- src/report/RebuildReport.php
- src/Report/RebuildReportHandler.php
+ src/Report/RebuildReport.php
+ src/Report/RebuildReportHandler.php
```

- Verify: run discovery on a case-sensitive filesystem.

### `MBR028` — empty discovery result

- Change location: `ComposerDirectoryClassSource` construction in build bootstrap.

```diff
 $source = new ComposerDirectoryClassSource(
-    directories: [__DIR__ . '/empty'],
-    namespacePrefixes: ['App\\Messages\\'],
+    directories: [__DIR__ . '/../src'],
+    namespacePrefixes: ['App\\'],
 );
```

- Verify: require the intended binding count or only the explicitly accepted warning.

### `MBR029` — `bindingId` belongs to the wrong role

- Change location: the Query/Request/Event handler attribute.

```diff
-#[Handler(bindingId: 'reports.view')]
+#[Handler]
 public function __invoke(FindReport $query): ReportView {}
```

For an Event, use `#[Handler(subscriptionId: 'reports.audit')]`.
- Verify: the artifact records an identity allowed for the role.

### `MBR030` — invalid local middleware

- Change location: the middleware class, `#[Handler]`, and application service resolver/container.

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

// The same application service scope that resolves handlers.
$container->set(AuditMiddleware::class, new AuditMiddleware($audit));
```

- Verify: resolve the middleware through the production container and rebuild the registry.

### `MBR031` — Class Discovery bridge failed

- Change location: the registry build composition and its explicit Class Discovery source.

```diff
 use Wolfcharaa\ClassDiscovery\ComposerJsonSource;
 use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\ClassDiscoveryRegistrySource;

 $source = new ClassDiscoveryRegistrySource(new ComposerJsonSource(
-    '/wrong/application/composer.json',
+    __DIR__ . '/composer.json',
 ));
```

- Verify: compile the registry and run `registry:check`; if it still fails, inspect the protected `DiscoveryFailed` in `getPrevious()` without exposing its nested message.

## Runtime composition (`MBC`)

### `MBC001` — synchronous target has a route

- Change location: application composition after loading the registry and before creating the bus/runtime.

```diff
 $routes = new DeliveryRoutes([
-    FindReport::class => new DeliveryRoute(ProfileId::Default, PolicyId::Reliable),
 ]);
+// Preferred: derive only allowed durable routes from the registry.
+$routes = DeliveryRoutes::fromRegistry($registry);
```

- Verify: composition preflight has no unused route.

### `MBC002` — overridden routes omit a Command

- Change location: the overridden route map in the composition root.

```diff
-$routes = new DeliveryRoutes([]);
+$routes = DeliveryRoutes::fromRegistry($registry);
```

When an override is required, use the exact Command `bindingId` as key and its `DeliveryRoute` as value.
- Verify: `doctor` sees the complete durable plan.

### `MBC004` — policy is not registered

- Change location: the immutable policy catalog next to `PostgresRuntime::create()`.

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

- Verify: the registry rule resolves the policy reference.

### `MBC005` — idempotency lacks an atomic boundary

- Change location: the durable runtime composition root; the boundary must own the same transaction as the protected effect.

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

- Verify: `doctor` confirms the boundary before a worker starts.

### `MBC006` — lost retry lacks idempotency

- Change location: the `DeliveryPolicy` declaration in application composition.

```diff
 $policy = new DeliveryPolicy(
     PolicyId::Reliable,
-    idempotent: false,
-    retryLostAttempts: true,
+    idempotent: true,
+    retryLostAttempts: true,
 );
```

After enabling it, add the exact resolver and atomic boundary shown under `MBC005`.
A new `DeliveryPolicy` rejects the invalid combination immediately; `MBC006`
also protects loaded/legacy configuration during preflight.
- Verify: policy preflight passes.

### `MBC007` — resolver refers to a stale target

- Change location: `IdempotencyIdentityResolvers` in the composition root.

```diff
 $identities = new IdempotencyIdentityResolvers([
-    new TargetIdempotencyResolver('reports.old-handler', new RebuildReportIdentity()),
+    new TargetIdempotencyResolver('reports.rebuild', new RebuildReportIdentity()),
 ]);
```

The string must equal the exact compiled `bindingId`, not an approximate class name.
- Verify: every resolver target exists in the artifact.

### `MBC008` — idempotent target lacks a resolver

- Change location: the resolver catalog passed to `IdempotencyRuntime`.

```diff
 $identities = new IdempotencyIdentityResolvers([
     new TargetIdempotencyResolver('reports.email', new EmailIdentity()),
+    new TargetIdempotencyResolver('reports.rebuild', new RebuildReportIdentity()),
 ]);
```

- Verify: one business identity is stable for a repeated intent.

### `MBC009` — Command lacks `#[Delivery]`

- Change location: the same Command method that carries `#[Handler]`.

```diff
 #[Handler(bindingId: 'reports.rebuild')]
+#[Delivery(ProfileId::Default, PolicyId::Reliable)]
 public function __invoke(RebuildReport $command): void {}
```

- Verify: the rebuilt binding contains a durable route.

### `MBC010` — multiple `#[Delivery]` attributes

- Change location: repeatable attributes on one handler method.

```diff
 #[Handler(bindingId: 'reports.rebuild')]
 #[Delivery(ProfileId::Default, PolicyId::Reliable)]
-#[Delivery(ProfileId::Heavy, PolicyId::Reliable)]
 public function __invoke(RebuildReport $command): void {}
```

- Verify: the artifact contains one compiled route per binding.

### `MBC011` — Query/Request has `#[Delivery]`

- Change location: the Query/Request declaration and then the generated artifact.

```diff
 #[Handler]
-#[Delivery(ProfileId::Default, PolicyId::Reliable)]
 public function __invoke(FindReport $query): ReportView {}
```

- Verify: rebuild the artifact rather than reuse an old copy.

### `MBC012` — invalid route enum arguments

- Change location: application enum declarations and `#[Delivery]` arguments.

```php
// Incorrect: strings do not implement typed IDs.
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

- Verify: `Delivery`/`DeliveryRoute` constructors and registry compilation pass.

### `MBC013` — profile is not registered

- Change location: worker topology in the composition root before `PostgresRuntime::create()`.

```diff
 $profiles = new WorkerProfiles([
     new WorkerProfile(ProfileId::Default),
+    new WorkerProfile(ProfileId::Heavy, parallelism: 4),
 ]);
```

- Verify: `doctor` confirms a matching worker pool.

## Runtime failures (`MBD`)

### `MBD001` — synchronous dispatch failed

- Change location: the caller boundary around synchronous `MessageBus::dispatch()` and the handler/middleware/DI service that actually failed.

```diff
 try {
     $view = $bus->dispatch(new FindReport($id));
 } catch (Throwable $failure) {
-    throw new RuntimeException('dispatch failed');
+    $logger->error('Report query failed', ['exception' => $failure]);
+    throw $failure; // or wrap with previous: $failure
 }
```

- Verify: the same dispatch returns its expected result without `dispatch_failed`.

### `MBD101` — payload decode failed

- Change location: the codec registry/upcaster chain in the new build before any worker starts.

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

The upcaster must transform the retained shape to the current DTO; otherwise stop the consumer and perform an explicit migration/drain.
- Verify: retained bytes decode under the target build before any handler runs.

### `MBD102` — target resolution failed

- Change location: release artifact selection and handler identity; do not retarget during retry.

```diff
-$artifact = (new RegistryArtifactStore())->load('/app/registry-next.json');
+$artifact = (new RegistryArtifactStore())->load(
+    '/app/registry-release-2026-11-30.json',
+    expectedApplicationBuildId: 'release-2026-11-30',
+);
```

Restore the build containing the retained target or complete a controlled migration/drain before removing it.
- Verify: `doctor` resolves it under the expected build fingerprint.

### `MBD103` — context creation failed

- Change location: factory registration in the composition root; this fails after claim but before handler invocation.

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

Use the complete wiring shown under `MBR006`; do not catch and replace the factory exception.
- Verify: production composition creates the context for the reported binding.

### `MBD104` — handler resolution failed

- Change location: the `HandlerServiceResolver`/DI scope passed to both bus and worker runtime.

```diff
 $handlers = new HandlerServices([
-    // RebuildReportHandler is absent
+    RebuildReportHandler::class => new RebuildReportHandler($reports),
+    AuditMiddleware::class => new AuditMiddleware($audit),
 ]);
```

A container adapter's `get()` must return the exact object and preserve its original container exception.
- Verify: resolve the target through the production container and run `doctor`.

### `MBD105` — handler execution failed

- Change location: the application handler, external adapter, and assigned delivery policy.

```diff
 public function __invoke(RebuildReport $command): void
 {
-    $this->storage->write($command->reportId);
-    $this->mailer->send($command->reportId); // retry may send twice
+    $this->reports->rebuildOnce($command->reportId); // stable business identity
+    $this->outbox->enqueueReportReady($command->reportId); // same domain transaction
 }
```

- Verify: the same identity produces one expected committed result.

### `MBD106` — idempotency boundary failed

- Change location: `IdempotencyIdentityResolver` plus the atomic boundary in durable composition.

```php
public function resolve(Message $message, string $targetId): IdempotencyIdentity
{
    if (!$message instanceof RebuildReport) {
        throw new InvalidArgumentException('Expected RebuildReport.');
    }

    // Incorrect: new IdempotencyKey(bin2hex(random_bytes(16))) changes on every retry.
    $intent = json_encode(['report_id' => $message->reportId], JSON_THROW_ON_ERROR);

    return new IdempotencyIdentity(
        $targetId,
        new IdempotencyKey($message->reportId),
        new IntentFingerprint('sha256', 1, hash('sha256', $intent)),
    );
}
```

Register the resolver and `PostgresAtomicIdempotencyBoundary($pdo)` as shown under `MBC005`.
- Verify: repeating one intent yields one committed result.

### `MBD107` — classifier itself failed

- Change location: the application `FailureClassifier` implementation passed to the runtime.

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

- Verify: classification is deterministic for the preserved primary failure.

### `MBD108` — settlement failed

- Change location: PostgreSQL deploy/runtime health and the operator recovery path, not a handler catch.

```diff
-// Blind replay immediately after settlement failure.
-$deliveries->replay($deliveryId, $policy, $actor);
+$schema = new PostgresSchemaManager($pdo, 'message_bus');
+$schema->validate();
+$status = $deliveries->status($deliveryId);
+// Replay only after reconciling authoritative status/outcome_unknown.
```

- Verify: the backend exposes one authoritative settled or recoverable state.

### `MBD109` — worker fork failed

- Change location: the worker image/process bootstrap before constructing `PcntlWorkerSupervisor`.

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

Do not emulate a successful fork after `-1`; repair the image, process capacity, or permissions.
- Verify: a child process reaches the intended worker profile.

### `MBD110` — lease ownership was lost

- Change location: worker scheduling/recovery composition; application code must not settle an old claim manually.

```diff
-// The old process reuses a saved ClaimedDelivery after losing the lease.
-$worker->execute($staleClaim);
+$report = $deliveryMaintenance->recoverExpired(limit: 100);
+// A new worker obtains a new fenced claim through runOnce()/claim.
```

- Verify: only the current owner can settle the attempt.

### `MBD111` — delivery acceptance failed

- Change location: the producer boundary around durable `dispatch()` and backend reconciliation.

```diff
 try {
     $receipt = $bus->dispatch($command);
 } catch (CommandNotAccepted $failure) {
-    $bus->dispatch($command); // outcome of the first accept is unknown
+    $logger->critical('Delivery acceptance is unknown', [
+        'message_id' => $failure->messageId?->value,
+        'target_id' => $failure->targetId,
+        'exception' => $failure,
+    ]);
+    throw $failure; // operator checks the backend by identity first
 }
```

- Verify: retry only after proving the delivery was not already accepted.

## Operator CLI (`MBCLI`)

### `MBCLI001` — invalid input

- Change location: operator command arguments; no library mutation has started.

```diff
-vendor/bin/message-bus delivery:status --delivery-id=bad
+vendor/bin/message-bus delivery:status --delivery-id=delivery:01JREPORT42
```

Run `vendor/bin/message-bus delivery:status --help` first when the command grammar is unknown.
- Verify: the command returns its documented success exit code.

### `MBCLI002` — state conflict

- Change location: the operator flow between reading status and requesting a mutation.

```bash
# Incorrect: repeat the old mutation blindly.
vendor/bin/message-bus delivery:replay \
  --delivery-id="$DELIVERY_ID" --policy=manual \
  --actor=operator --reason='approved replay'

# Corrected flow: read current state first.
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID" --format=json
# Replay only when the current state allows that transition.
```

- Verify: the mutation applies to current state without bypassing the guard.

### `MBCLI003` — backend failure

- Change location: deploy schema/credentials/backend health named by `stage` and `subject`.

```bash
# Incorrect: this loop repeats the same backend failure.
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID"

# Corrected: run a safe preflight before repeating the original command.
vendor/bin/message-bus schema:validate --format=json
vendor/bin/message-bus delivery:status --delivery-id="$DELIVERY_ID" --format=json
```

- Verify: run a read-only preflight before repeating the original command.

### `MBCLI004` — unexpected host failure

- Change location: host `MESSAGE_BUS_BOOTSTRAP`, DI adapter, or application exception handler.

```php
// Incorrect: bootstrap prints the exception and then throws it again.
try {
    return require __DIR__ . '/message-bus-container.php';
} catch (Throwable $failure) {
    fwrite(STDERR, (string) $failure); // produces a duplicate raw rendering
    throw $failure;
}

// Corrected: bootstrap only constructs composition; the supported CLI renders once.
return require __DIR__ . '/message-bus-container.php';
```

Use `exception_type` to locate the protected log and reproduce the adapter through the public API.
- Verify: the isolated supported path succeeds or shows a reproducible library contract violation.

After correction, follow the shared sequence in
[Troubleshooting diagnostics](troubleshooting-diagnostics.md): verify the
smallest boundary, run registry/doctor preflight, and only then repeat the
operation according to `retry_guidance`.
