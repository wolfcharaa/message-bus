---
doc_id: reference.diagnostics
contract_revision: 14
---

# Diagnostics reference

<a href="../../ru/reference/diagnostics.md">Русская версия</a>

This is the complete reference for the library-owned `MBR`, `MBC`, `MBD`, and `MBCLI` codes. A code identifies a stable rule. The diagnostic itself names the owner, cause, correction, verification, and retry condition; registry diagnostic JSON also keeps its self-contained English `message`. The stable CLI error JSON shape remains unchanged. Automation should compare structured fields rather than parse prose.

For the safe response sequence rather than code lookup alone, start with the
[diagnostic troubleshooting guide](../guides/troubleshooting-diagnostics.md).
The incorrect and corrected fragment for every code is in the
[diagnostic examples catalog](../guides/diagnostic-examples.md).
To render a safe human headline in English, Russian, or a host-owned locale,
use the [diagnostic localization guide](../guides/localizing-diagnostics.md).
The code remains the translation ID and automation contract.

## Reading a diagnostic

A registry diagnostic contains:

- `code` and `rule`: stable rule identifier;
- `severity`: `error` or `warning`;
- `message`: complete human-readable explanation;
- `summary`: concise statement of what the library observed;
- `owner`: the first responsible boundary from `DiagnosticOwner`, not an assignment of legal blame;
- `cause`: a safe explanation without payloads, secrets, or arbitrary exception messages;
- `remediation`: the concrete developer or operator correction;
- `verification`: the smallest check after correction;
- `retry_guidance`: the safe retry rule or an explicit warning against blind retry;
- `symbol`: class, `Class::method`, message name, context class, or target that failed;
- `subject_kind`: `symbol` for compiler rules or `target` for runtime configuration;
- `expected` and `actual`: violated contract and observed declaration/configuration;
- `cause_class`: original scanner/autoload/attribute exception class;
- `source_path`: exact declaration/configuration file when the failure is file-bound.

A private static handler in human-readable CLI output, for example, produces:

```text
1. ERROR [MBR002] A method marked as a handler has an invalid attribute count, visibility, or static modifier.
   subject: symbol "App\QueryHandler::handle"
   expected: exactly 1 #[Handler] attribute on a public non-static method
   actual: 1 #[Handler] attribute(s), private, static
   owner: application_developer
   cause: A handler method has the wrong attribute count, visibility, or static modifier.
   fix: Leave exactly one #[Handler] on one public non-static method.
   verify: Rebuild the registry artifact and run registry:check; this code must no longer be emitted.
   retry: Do not start producers or workers until registry verification passes.
```

`RegistryCompilationResult::requireRegistry()` keeps its exception text concise: it shows the first code, subject, summary, and correction, then directs the developer to `registry:check` for the complete list. The full typed list remains available through `InvalidMessageBusConfiguration::$diagnostics`, and the first throwable through `getPrevious()`. A library exception therefore does not swallow a DI/autoload/scanner error or repeat every structured field in a stack trace.

## Registry compiler (`MBR`)

| Code | Exact condition and location | Correction |
| --- | --- | --- |
| `MBR001` | A source class is not loadable or its autoloader/source file threw; `symbol` is the FQCN, discovery adds `source_path`, and `cause_class`/`previous` preserve the original cause. | Correct Composer/DI autoload or the named file. For a thrown cause start with `getPrevious()`, then rebuild autoload/artifact. |
| `MBR002` | A method has `#[Handler]`, but the attribute count is not one, the method is not public, or it is static; `symbol` is `Class::method` and `actual` lists count, visibility, and modifier. | Leave exactly one `#[Handler]` on one public non-static method. |
| `MBR003` | A handler has zero or more than two parameters; `actual` is the exact count. | Declare one message parameter and, only when required, one context parameter. |
| `MBR004` | The first parameter type is missing, built-in, union/intersection, not loadable, or does not implement `Message`; `actual` is the declared reflection type. | Use one named, Composer-loadable class implementing exactly one message role. |
| `MBR005` | The second parameter is not one named, loadable `MessageContext` subtype; `actual` is its declared type. | Type it with the exact application context interface/class. |
| `MBR006` | A valid context class has no exact factory in `MessageContextFactoryResolver`; `symbol` is the context class. | Register a factory for that exact class; a parent or sibling does not match. |
| `MBR007` | A Command or Event handler does not explicitly return `void`; `actual` is its type or `not declared`. | Add an explicit `: void`. |
| `MBR008` | A Query or Request handler has no return type. | Declare the result type promised by the message contract. |
| `MBR009` | A Query handler explicitly returns `void`. | Declare a non-void type matching `Query<TResult>`. |
| `MBR010` | An Event handler has a null or empty `subscriptionId`; `symbol` is the handler method. | Set a stable `#[Handler('subscription.id')]` identity. |
| `MBR011` | A non-Event handler declares an Event-only `subscriptionId`; `actual` includes the ID. | Remove the argument; only Event subscriptions have independent IDs. |
| `MBR012` | A durable Command or Event has other than exactly one `#[MessageName]`; `actual` is the count. | Put exactly one valid `#[MessageName('wire.name')]` on the message class. |
| `MBR013` | A message implements none or multiple roles from `Query`, `Request`, `Command`, `Event`; `actual` lists them. | Implement exactly one role interface. |
| `MBR014` | A Query, Request, or Command has zero or multiple compiled handlers; `symbol` is the message class and `actual` is the count. | Make exactly one valid handler discoverable. Fix earlier handler diagnostics before adding another handler. |
| `MBR015` | Two bindings for one message have the same ID; `actual` lists duplicates. | Give Event subscriptions unique IDs; non-Event messages must retain one handler. |
| `MBR016` | Two durable classes use the same `MessageName`; `symbol` is the wire name and `actual` names both classes plus source paths when discovery knows them. This is a developer contract error: two persisted message types claim one decoder identity. | Keep the existing owner when retained payloads may use the name. Give the other class a unique `#[MessageName]`; if ownership must move, migrate or drain retained messages first. Rebuild the registry afterward. |
| `MBR017` | Constructing `#[Handler]` threw, normally because `subscriptionId` or `bindingId` violates its grammar; `cause_class` preserves the exception type. | Make both IDs match `[a-z0-9][a-z0-9._:-]{2,127}`. |
| `MBR018` | A handler parameter is optional or variadic; `actual` identifies the parameter and violation. | Make every parameter required and non-variadic. |
| `MBR019` | The first parameter implements `Message` but is not instantiable, such as an interface or abstract class; `actual` is that type. | Handle a concrete message class. |
| `MBR020` | Constructing `#[MessageName]` threw; `symbol` is the durable class and `cause_class` preserves the exception type. | Match `[a-z][a-z0-9._:-]{2,127}`. |
| `MBR021` | `composer/class-map-generator` is absent or does not match `^1.8`; `symbol` is the package name. | Install `composer/class-map-generator:^1.8` in the registry compilation environment. Use `--dev` only when a build stage creates the artifact before production `--no-dev`; install it as a normal dependency when compilation happens afterwards. |
| `MBR022` | The explicitly supplied root `composer.json` is missing, unreadable, or invalid JSON; `source_path` identifies it and `cause_class` preserves the decode/read failure. | Correct the path, permissions, or JSON. The library intentionally does not search for another composer.json through cwd. |
| `MBR023` | Production `autoload.psr-4`/`autoload.classmap` is absent, malformed, or references a missing root; `symbol` identifies the mapping. | Correct root `autoload` and make the path exist. `autoload-dev` and `files` do not replace a production mapping. |
| `MBR024` | Directory traversal or the PHP declaration parser threw; `symbol` lists scan roots, while `cause_class` and `previous` preserve the original type. | Check PHP file permissions/readability and inspect `getPrevious()`. |
| `MBR025` | One FQCN is declared in multiple discovered files; `actual` lists every path. | Remove/rename the duplicate declaration or exclude the extra directory from production mappings. |
| `MBR026` | A declaration is below a PSR-4 root but its FQCN does not match the exact expected path; `source_path` is the actual file and `expected` is the correct location. | Move the file or correct namespace/class name, then rebuild autoload and registry. |
| `MBR027` | Two discovered path prefixes differ only by ASCII letter case and behave differently on case-insensitive filesystems. | Keep one directory/file spelling and correct namespaces/references. |
| `MBR028` | The scan completed without any eligible declaration; this is a `warning` and `actual` reports the exact zero result. | Check roots, namespace prefixes, and exclusions. If an empty registry is intended, log the warning without failing. |
| `MBR029` | A Query, Request, or Event handler declares the Command-only `bindingId`; `symbol` names the exact handler method. | Remove `bindingId`. Use it only on a Command handler; Event handlers keep their identity in `subscriptionId`. |
| `MBR030` | A class in `#[Handler(middleware: [...])]` is missing, not autoloadable, or does not implement `HandlerMiddleware`; `symbol` names the exact handler method and `actual` identifies the list index and value. | Correct the class reference, implement `HandlerMiddleware`, register it in the same DI scope as handlers, then rebuild the registry artifact. |
| `MBR031` | The optional Class Discovery adapter failed before it could provide MessageBus registry candidates; `actual` contains only the safe Class Discovery code and phase. | Correct the explicit source, inspect the protected `previous` chain for operational detail, then rebuild and verify the registry artifact. |

## Runtime configuration (`MBC`)

`RegistryCompiler` emits attribute codes `MBC009`–`MBC012` while creating the
artifact. `DeliveryRoutes::fromRegistry()`, `RuntimeConfigurationRule`, and
`PostgresRuntime::create()` validate the loaded/overridden plan. `symbol` and
`message` identify the exact compiled target. When attribute construction
throws, `cause_class` and `InvalidMessageBusConfiguration::getPrevious()` retain
the original throwable.

| Code | Exact condition | Correction |
| --- | --- | --- |
| `MBC001` | A Query or Request target has an explicit route although synchronous dispatch will not use it; `actual` names the exact profile and policy enum cases. | Remove the unused `DeliveryRoute` for the target in `symbol`. |
| `MBC002` | A Command target has no route in an explicitly overridden `DeliveryRoutes` map. | Configure one durable route for the Command target ID in `symbol`, or derive the complete map from the registry. |
| `MBC004` | A durable route references an exact `DeliveryPolicyId` enum case absent from `DeliveryPolicies`; `actual` lists the registered policies. | Register that same enum case or correct the handler route. |
| `MBC005` | An idempotent policy is used without an `IdempotencyRuntime` atomic boundary. | Compose `IdempotencyRuntime` with the durable runtime. |
| `MBC006` | `retryLostAttempts=true` while `idempotent=false`. | Enable idempotency with a correct atomic boundary or disable automatic retry. |
| `MBC007` | An identity resolver references a target absent from the compiled registry. | Remove/correct the stale ID or make the intended target discoverable. |
| `MBC008` | An idempotent target has no resolver for its exact target ID. | Register a target-scoped resolver for `symbol`. |
| `MBC009` | A Command handler has no `#[Delivery]`, or a loaded Command binding has no compiled route; `expected` names the exact handler method. | Add one `#[Delivery(profile, policy)]` to that Command method and rebuild the registry artifact. An Event may intentionally omit it for inline publication. |
| `MBC010` | A Command or Event handler has more than one `#[Delivery]`; `actual` contains the exact count and method. | Leave exactly one declaration on a Command and at most one on an Event, then rebuild the artifact. |
| `MBC011` | A Query or Request handler declares `#[Delivery]`, or a loaded synchronous binding contains a route. | Remove the attribute/route; synchronous roles use no delivery route, then rebuild the artifact. |
| `MBC012` | Constructing `#[Delivery]` or its `DeliveryRoute` failed; `actual` names the exception and reason, `cause_class` identifies its type, and `previous` preserves it. | Pass application enum cases implementing `WorkerProfileId` and `DeliveryPolicyId`; both must be backed by non-empty strings. Correct the handler named by `expected`, then rebuild the artifact. |
| `MBC013` | A durable route references an exact `WorkerProfileId` enum case absent from `WorkerProfiles`; `actual` lists the registered profiles. | Register that same enum case in `WorkerProfiles` or correct the route before starting producers or workers. |

## Runtime failure descriptors (`MBD`)

`FailureDiagnostic` is a safe descriptor retained in status and emitted with runtime events. `summary` starts with the code; `stage`, `failure_class`, optional `related_failure_class`, `fingerprint`, and typed `advice: DiagnosticAdvice` remain separate. `normalized()` adds `owner`, `cause`, `remediation`, `verification`, and `retry_guidance`. Arbitrary exception messages, traces, payloads, and secrets are excluded. The original throwable remains in the synchronous exception chain and is passed to `RuntimeFailureSink` where available.

| Code / stage | What failed | What to inspect |
| --- | --- | --- |
| `MBD001` / `dispatch` | Dispatch failed before returning a result. | `failure_class`, message class/ID, correlation ID, target ID, and thrown exception. |
| `MBD101` / `payload_decode` | A persisted payload failed codec identity, object-graph fingerprint, byte/depth limit, or decoding validation before target resolution. | Compare the stored message name/version/codec/fingerprint, size, and depth with the registered decoder and `PayloadLimits`; inspect `PayloadCodecMismatch`, `PayloadObjectGraphMismatch`, `PayloadSizeExceeded`, or `PayloadDepthExceeded` through `RuntimeFailureSink`. A depth error retains the parser cause. The handler was not invoked. |
| `MBD102` / `target_resolution` | A persisted target is absent or incompatible with the compiled registry. | Target ID, registry/build fingerprint, deployment compatibility, `failure_class`. |
| `MBD103` / `context_creation` | The handler context factory failed. | Handler/context registration, delivery/attempt IDs, `failure_class`. |
| `MBD104` / `handler_resolution` | The DI container could not resolve the compiled handler or one of its policy/local middleware services. | Target and requested class plus the original container exception; the library does not replace it with a generic resolution error. |
| `MBD105` / `handler_execution` | The resolved handler threw while processing the message. | Target, message/delivery/attempt IDs, `failure_class`, original handler exception. |
| `MBD106` / `idempotency` | Identity resolution or the atomic idempotency boundary failed. | Target/attempt IDs, resolver/boundary configuration, `failure_class`. |
| `MBD107` / `failure_classification` | The application classifier threw while handling another failure. | Classifier `failure_class` and primary `related_failure_class`. |
| `MBD108` / `delivery_settlement` | Persisting the failed-delivery outcome also failed. | Settlement `failure_class`, primary `related_failure_class`, delivery/attempt IDs. |
| `MBD109` / `worker_fork` | The supervisor could not fork a worker child. | Worker/profile metadata and `failure_class`. |
| `MBD110` / `lease_recovery` | Recovery found that the worker no longer owns the attempt. | Delivery/attempt IDs, lease timing, worker identity, backend state. |
| `MBD111` / `delivery_acceptance` | The durable backend did not accept a Command or Event delivery. | Message/target IDs, backend `failure_class`, `CommandNotAccepted` fields. |

Persisted schema-1 descriptors keep the original `schema`, `code`, `stage`, `summary`, `failure_class`, `related_failure_class`, and `fingerprint` fields: advice is deliberately derived from the code instead of being written to retained JSON. Older values remain readable; decoding verifies the stable code and fingerprint and replaces the old display summary with the current canonical one. A normalized `RuntimeEvent` with a known `failure_code` additionally receives `failure_owner`, `failure_cause`, `failure_remediation`, `failure_verification`, and `failure_retry_guidance`.

## CLI failures (`MBCLI`)

Every stable CLI error object contains `code`, `type`, `stage`, `message`, `exception_type`, and optional `subject`. Without changing that frozen JSON schema, its safe `message` now contains `Owner`, `Cause`, `Fix`, `Verify`, and `Retry`, but never copies the arbitrary exception message. Human-readable output prints the same values as separate lines once instead of rendering one failure repeatedly.

| Code / type | Meaning | Next check |
| --- | --- | --- |
| `MBCLI001` / `invalid_input` | A command option or constructed value failed validation. | Use `stage`, `subject`, and command help to find the accepted grammar. |
| `MBCLI002` / `state_conflict` | The mutation conflicts with retained state or revision. | Re-read status/revision and retry only if still valid. |
| `MBCLI003` / `backend_failure` | A PDO-backed command operation failed. | Locate the record by `stage`/`subject`, then inspect protected backend logs. |
| `MBCLI004` / `internal_failure` | An unexpected non-input, non-state, non-PDO failure escaped. | Use `stage`, `subject`, `exception_type`, and protected logs. |

## Composer discovery and misplaced classes

`ComposerDirectoryClassSource` scans every PHP declaration inside explicitly
selected production roots, so a misplaced class is now visible as `MBR026`
instead of disappearing. It also emits `MBR025` for duplicate FQCNs and
`MBR027` for case collisions.

Other `RegistryClassSource` implementations can diagnose only classes they return:

1. An explicit entry that is not autoloadable produces `MBR001` with the exact class.
2. A discovered handler whose first parameter is not a loadable message class produces `MBR004` with `Class::method` and the declared type.
3. A discovered Query, Request, or Command whose handler is missing from the classmap produces `MBR014` with `actual: 0 compiled handler(s)`.
4. A class physically outside explicitly selected Composer mappings/directories is deliberately outside the scan boundary and is not diagnosed.

Catch the fourth case at the autoload boundary:

```bash
composer dump-autoload --optimize --strict-psr
```

Use [Composer directory discovery](../getting-started/composer-directory-discovery.md) for new integrations. `ComposerClassMapSource` remains available for an already generated classmap. Rebuild the registry artifact after correcting autoload metadata.

Diagnostics use deterministic class/method order. Fix an earlier signature or attribute error before a later cardinality error such as `MBR014`: the missing binding can be a consequence of the first rejection.

Exact signatures are in the [public API](public-api.md); source and compatibility catalogs are normative if prose conflicts with executable behavior.
