---
doc_id: guides.troubleshooting-diagnostics
contract_revision: 6
---

# Diagnose and resolve failures

<a href="../../ru/guides/troubleshooting-diagnostics.md">Русская версия</a>

This guide owns the response sequence for all 59 stable MessageBus codes: 31
`MBR`, 12 `MBC`, 12 `MBD`, and 4 `MBCLI`. `MBR028` is a warning; the other codes
describe failures. The exact field contract for each code lives in the
[diagnostics reference](../reference/diagnostics.md); this guide explains the
likely cause, primary correction owner, safe action, and verification path.
For incorrect-versus-corrected code for every stable code, use the
[diagnostic examples catalog](diagnostic-examples.md).

MessageBus emits that core meaning in the diagnostic itself: `owner` names the
first responsible boundary, `cause` explains why it happened, `remediation`
gives the correction, `verification` gives the check, and `retry_guidance`
states when another attempt is safe. The reference adds depth and examples; it
is not required merely to decode a library message.

## Safe response sequence

1. Preserve the original exception and its complete `previous` chain. Do not
   replace a DI container, handler, codec, or backend failure with a generic
   application error.
2. Record structured context: code, stage, symbol/target, expected, actual,
   message/delivery/attempt ID, `failure_class`, and `related_failure_class`
   where available.
3. Read `owner`, `cause`, and `remediation` from the diagnostic itself; the
   code prefix additionally locates the technical boundary.
4. Correct the named cause. Open the exact-code example when useful.
5. Repeat the smallest check, then rebuild the registry artifact or retry only
   the affected delivery according to its policy.

| Prefix | Boundary | Source of facts | Action |
| --- | --- | --- | --- |
| `MBR` | Registry discovery/compilation | `RegistryDiagnostic`: `symbol`, `source_path`, `expected`, `actual`, `cause_class`; original cause in `previous` | Correct mapping/declaration/autoload and compile again. Do not start the runtime. |
| `MBC` | Runtime configuration validation | Target, route, policy, idempotency/resolver fields | Correct the composition root and repeat preflight. Do not retry a delivery. |
| `MBD` | Dispatch or worker attempt | Runtime event/status, IDs, failure classes, and original throwable | Locate the failed boundary, inspect protected logs, and retry only through `FailureCategory`/policy. |
| `MBCLI` | Operator CLI | `stage`, `subject`, `exception_type`, exit code | Correct input/state or continue in protected backend/application logs. |

## Choose the correction owner

A prefix and stage locate the boundary; they do not automatically assign blame.
For example, `MBD108` is raised by library settlement code, but an unavailable
database, an unapplied schema, or a faulty host adapter can be the cause. Start
with the owner named in the tables below:

| Owner | Responsibility |
| --- | --- |
| Application developer | Message/handler declarations, handler business code, application classifier, and local middleware. |
| Integrator | DI, context factories, routes, policies, profiles, idempotency, and the composition root. |
| Build/release | Composer mappings, registry artifact, and compatibility between a build and retained payloads/targets. |
| Operator/infrastructure | PostgreSQL, processes, permissions, leases, operating-system resources, and CLI execution. |
| Data/migration | Retained payload, codec/fingerprint, durable name, and target identity. |
| Library maintainer | A reproducible violation of the public contract with valid input; escalation criteria appear below. |

## Use the right channel first

- A synchronous dispatch failure returns to the caller unchanged. The full
  throwable is the primary cause; `dispatch_failed` is for correlation and
  automation.
- A worker passes the original failure to `RuntimeFailureSink`, while the safe
  `FailureDiagnostic` is retained in the runtime event and delivery status.
- The CLI deliberately excludes arbitrary exception messages, traces, payloads,
  and credentials. `MBCLI` locates the operation; detail remains in protected
  application/backend logs.

## Distinguish one failure from repeated host rendering

The supported MessageBus CLI renders one human-readable error block. Use
`--format=json` when another tool must consume exactly one versioned object.
If a raw application bootstrap prints the same uncaught exception as `Fatal
error`, `PHP Fatal error`, and a framework console error, that is one failure
rendered by PHP `display_errors`, PHP `log_errors`, and the host framework. Fix
the first stable MessageBus code once; configure the host's CLI error display
and logging separately instead of treating the repeated text as three bus
attempts.

For registry output, read the fields in this order: `code` identifies the rule,
`summary` says what happened, `subject`/`source` says where, `expected` versus
`actual` explains the developer mistake, `owner`/`cause` identifies who starts
the correction and why, `fix` comes from `remediation`, and `verify`/`retry`
complete the safe response.

## Complete recovery map

### `MBR`: registry discovery and compilation

An `MBR` means the runtime should not start yet. Correct diagnostics for one
symbol from earliest to latest: `MBR014` is often a consequence of an earlier
attribute, signature, or autoload error that prevented a binding from compiling.

| Code | Primary owner and cause | Recovery |
| --- | --- | --- |
| `MBR001` | Developer / build: the supplied class is not autoloadable, or its file/autoloader threw. | Inspect `source_path`, `cause_class`, and `getPrevious()`. Correct namespace, syntax, dependency, or Composer mapping; run `composer dump-autoload --optimize --strict-psr`, then rebuild the registry. |
| `MBR002` | Developer: a method has other than one `#[Handler]`, is not `public`, or is `static`. | Leave one attribute on one public non-static method named by `symbol`. |
| `MBR003` | Developer: the handler has other than one or two parameters. | Keep one required message and, only when needed, one required `MessageContext`. |
| `MBR004` | Developer / build: the first parameter is not one loadable concrete message type. | Replace a built-in/union/intersection/unknown type with a Composer-loadable class implementing exactly one MessageBus role. |
| `MBR005` | Developer: the second parameter is not one loadable `MessageContext` subtype. | Type the exact application context interface/class or remove the second parameter. |
| `MBR006` | Integrator: no factory is registered for the exact context class. | Register a factory for the class in `symbol`; a parent or sibling factory is not an exact match. |
| `MBR007` | Developer: a Command/Event handler does not declare `: void`. | Add explicit `void`; a durable handler result is not a dispatch result. |
| `MBR008` | Developer: a Query/Request handler declares no return type. | Declare the result promised by `Query<TResult>` or `Request<TResult>`. |
| `MBR009` | Developer: a Query handler returns `void`. | Replace `void` with the result type and return a value on every branch. |
| `MBR010` | Developer: an Event handler has no stable `subscriptionId`. | Set a non-empty unique ID in `#[Handler('subscription.id')]`; do not generate it at runtime. |
| `MBR011` | Developer: Query/Request/Command uses the Event-only `subscriptionId`. | Remove `subscriptionId`; use `bindingId` for a Command only when required. |
| `MBR012` | Developer: a durable Command/Event has zero or multiple `#[MessageName]` attributes. | Leave exactly one attribute with a stable wire name and rebuild the artifact. |
| `MBR013` | Developer: a message implements zero or multiple roles from `Query`, `Request`, `Command`, and `Event`. | Keep exactly one role interface; split different scenarios into separate message classes. |
| `MBR014` | Developer / build: Query/Request/Command has other than one valid binding. | Correct earlier `MBR` codes for the symbol, then check discovery roots/classmap and retain one handler. Do not add another handler to mask a missing binding. |
| `MBR015` | Developer: multiple bindings share one target/subscription identity. | Give Event handlers unique `subscriptionId` values; Query/Request/Command must retain one binding. |
| `MBR016` | Developer + data owner: two durable classes claim one persisted decoder identity. | Keep the existing owner when retained payloads may use the name and give the other class a unique `#[MessageName]`. To move ownership, migrate or drain payloads first, then rebuild the registry. |
| `MBR017` | Developer: the `#[Handler]` constructor rejected `bindingId` or `subscriptionId`. | Match `[a-z0-9][a-z0-9._:-]{2,127}`; inspect `cause_class`/`previous` for the exact argument. |
| `MBR018` | Developer: a handler parameter is optional or variadic. | Make every parameter required and non-variadic; defaults and `...$values` are unsupported. |
| `MBR019` | Developer: the message parameter is an interface, abstract class, or another non-instantiable class. | Use a concrete DTO message class. |
| `MBR020` | Developer: `#[MessageName]` failed validation. | Match `[a-z][a-z0-9._:-]{2,127}`; do not rename a retained wire name without migration/drain. |
| `MBR021` | Build/release: the compilation environment lacks compatible `composer/class-map-generator:^1.8`. | Install it in the stage that builds the artifact. If compilation occurs after production `--no-dev`, it must be a normal dependency. |
| `MBR022` | Build/release: the explicit `composer.json` is absent, unreadable, or invalid JSON. | Correct the exact path, permissions, and JSON; the library intentionally does not search cwd for another file. |
| `MBR023` | Build/release: production `autoload.psr-4`/`autoload.classmap` is malformed or references a missing root. | Correct root `autoload`, create the directory, and refresh autoload. `autoload-dev` and `files` do not replace a production mapping. |
| `MBR024` | Build/release / developer: directory traversal or PHP declaration parsing threw. | Check readability of scan roots and the PHP file in `source_path`; start with `getPrevious()`, then repeat discovery. |
| `MBR025` | Developer / build: one FQCN is declared in several discovered files. | Remove/rename the duplicate declaration or exclude the unintended production root; refresh autoload. |
| `MBR026` | Developer / build: namespace/FQCN does not match the exact PSR-4 path. | Move the file to `expected` or correct namespace/class name, then refresh autoload and registry. |
| `MBR027` | Developer / build: paths differ only by ASCII case and diverge across filesystems. | Choose one directory/file spelling, correct namespaces/references, and verify on a case-sensitive environment. |
| `MBR028` | Integrator / build: the bounded scan found no eligible declaration; this is a warning. | Check roots, namespace prefixes, and exclusions. Record it as expected only for an intentionally empty registry; otherwise stop the release. |
| `MBR029` | Developer: Query/Request/Event uses the Command-only `bindingId`. | Remove `bindingId`; Event identity belongs in `subscriptionId`. |
| `MBR030` | Developer / integrator: handler-local middleware is missing, not autoloadable, does not implement `HandlerMiddleware`, or is absent from DI. | Correct the class in `actual`, implement the contract, register it in handler scope, and rebuild the registry. |
| `MBR031` | Build/release: the optional Class Discovery bridge could not produce registry candidates. | Correct the explicit source named by `symbol`, inspect the protected `previous` chain, then rebuild and run `registry:check`. |

For classes outside the Composer boundary, start with:

```bash
composer dump-autoload --optimize --strict-psr
```

`ComposerDirectoryClassSource` diagnoses declarations inside selected production
roots. A file outside every explicitly selected mapping/directory is outside
the scan and cannot receive an `MBR`; correct the boundary through
[Composer directory discovery](../getting-started/composer-directory-discovery.md).

### `MBC`: runtime composition

An `MBC` means declarations were found, but the delivery plan or runtime
composition contradicts them. It is not a delivery retry: correct bootstrap and
obtain clean `registry:check`/`doctor` results first.

| Code | Primary owner and cause | Recovery |
| --- | --- | --- |
| `MBC001` | Integrator: Query/Request has a route that synchronous dispatch will not use. | Remove the route/`#[Delivery]` from the target in `symbol`; do not create a placeholder worker profile. |
| `MBC002` | Integrator: a Command is absent from an explicitly overridden `DeliveryRoutes` map. | Add the exact target ID or derive the complete map from the compiled registry. |
| `MBC004` | Integrator: a route references an unregistered exact `DeliveryPolicyId` enum case. | Register that enum case in `DeliveryPolicies` or correct the route; compare `actual` with available policies. |
| `MBC005` | Integrator: an idempotent policy has no atomic `IdempotencyRuntime`. | Compose the idempotency boundary into the same durable transaction or deliberately use a non-idempotent policy. |
| `MBC006` | Integrator: `retryLostAttempts=true` while `idempotent=false`. | Enable idempotency with stable identity and an atomic boundary, or disable lost-attempt retry. |
| `MBC007` | Integrator / release: an identity resolver points to a target absent from the registry. | Correct the stale target ID, remove the resolver, or restore the target to discovery; verify build/artifact. |
| `MBC008` | Integrator: an idempotent target has no exact target-scoped resolver. | Register a resolver for the ID in `symbol`; a global or neighboring resolver is not an exact match. |
| `MBC009` | Developer: a Command handler has no single compiled `#[Delivery]`. | Add `#[Delivery(profile, policy)]` to the exact method and rebuild the artifact. An Event may remain inline without it. |
| `MBC010` | Developer: a Command/Event handler has multiple `#[Delivery]` attributes. | Leave one on a Command and at most one on an Event. |
| `MBC011` | Developer: Query/Request declares `#[Delivery]`, or a loaded synchronous binding contains a route. | Remove the attribute/route and rebuild the artifact; a synchronous role does not use a worker. |
| `MBC012` | Developer: `#[Delivery]` arguments are not valid application enum cases implementing `WorkerProfileId`/`DeliveryPolicyId`. | Correct the handler in `expected`, use backed enums with non-empty string values, and inspect `cause_class`/`previous`. |
| `MBC013` | Integrator: a route references an unregistered exact `WorkerProfileId` enum case. | Register the case in `WorkerProfiles` or correct the route before starting producers/workers. |

### `MBD`: dispatch and worker attempts

An `MBD` records the runtime failure stage but does not always assign blame.
First correlate `failure_class`, `related_failure_class`, IDs, and the protected
`RuntimeFailureSink`. Do not replay or retry merely because a code starts with
`MBD`: apply the failure category and policy only after correcting the cause.

| Code | Primary owner and cause | Recovery |
| --- | --- | --- |
| `MBD001` | Developer / integrator: synchronous dispatch returned no result because a lower boundary threw. | Treat the original exception as the primary cause and IDs as correlation. Correct handler, middleware, DI, or the underlying boundary; do not replace the throwable with a generic error. |
| `MBD101` | Data/release / developer: a retained payload failed codec identity, fingerprint, size/depth limit, or decode validation. | Compare stored name/version/codec/fingerprint and `PayloadLimits` with the current decoder. Restore a compatible decoder or migrate/drain payloads; raise a limit only after validating size and resource risk. The handler did not run. |
| `MBD102` | Release/data: a retained target is absent or incompatible with the compiled registry/build. | Deploy the matching artifact or explicitly migrate/drain target identity. Do not blindly retarget retained delivery to a similar handler. |
| `MBD103` | Integrator / developer: a context factory threw. | Check the exact factory, its dependencies, and delivery data; correct the original throwable. The handler did not run. |
| `MBD104` | Integrator: DI could not resolve a handler or a policy/local middleware service. | Use target and requested class to correct container registration/factory/scope. The library preserves the original container exception. |
| `MBD105` | Application developer / external service: the handler threw during business processing. | Correct the original handler cause, classify transient/permanent outcomes, and retry only under policy/idempotency. |
| `MBD106` | Integrator / developer: identity resolution or the atomic idempotency boundary failed. | Check the target-scoped resolver, stable identity, transaction/connection boundary, and original throwable before retrying. |
| `MBD107` | Application developer: the failure classifier threw while classifying another failure. | Make the classifier return a category for expected inputs and separately inspect primary `related_failure_class`. Preserve the original handler failure. |
| `MBD108` | Operator / backend adapter: persisting the failed-delivery outcome also failed. | Restore database connectivity/schema/permissions and establish actual backend state by delivery/attempt ID. `failure_class` is settlement; `related_failure_class` is primary. Do not replay before checking state. |
| `MBD109` | Operator: the supervisor could not create a child process. | Check `pcntl_fork` availability, process/resource limits, permissions, and worker/profile metadata; verify a new child after correction. |
| `MBD110` | Operator / concurrency configuration: recovery found that the worker no longer owns the attempt lease. | Compare worker identity, clocks, lease duration, and backend owner. Do not settle from the old worker; size the lease for maximum work time and idempotency. |
| `MBD111` | Operator / integrator: the durable backend rejected a Command/Event delivery. | Use `CommandNotAccepted`, target/message IDs, and the original failure to check connection, schema, constraints, permissions, and availability. Retry dispatch only after proving the delivery was not accepted. |

### `MBCLI`: operator commands

The CLI deliberately hides arbitrary exception messages. `stage` identifies
the operation, `subject` identifies its object, and `exception_type` identifies
where to continue in protected logs.

| Code | Primary owner and cause | Recovery |
| --- | --- | --- |
| `MBCLI001` | Operator: an option, identifier, or constructed value failed validation. | Read `--help`, correct grammar/value for the reported `stage`/`subject`, and retry without changing retained state. |
| `MBCLI002` | Operator / concurrent process: the command conflicts with current state or revision. | Re-read status/revision, confirm the transition remains valid, then retry the mutation. Do not bypass the guard with a manual UPDATE. |
| `MBCLI003` | Operator / infrastructure: a PDO-backed operation failed. | Locate the backend log by `stage`/`subject`; check connectivity, schema, migrations, permissions, and availability. Retry after backend recovery. |
| `MBCLI004` | Integrator, host application, or library: an unexpected exception escaped input/state/PDO classification. | Use `stage`, `subject`, `exception_type`, and protected application logs. If a public-API minimal reproduction excludes host bootstrap/adapters, escalate as a possible library defect. Do not retry blindly. |

## When to escalate a library defect

A code raised from the library namespace alone does not prove library fault.
Escalate to maintainers when all of these conditions hold:

1. `actual`, public source, and the input declaration satisfy `expected`, yet
   the library still emits the diagnostic;
2. the failure repeats on a supported PHP version through the public API or
   supported CLI without an application-specific wrapper;
3. host DI/PDO, retained data, Composer mapping, permissions, external service,
   and application handler/classifier have been excluded;
4. a minimal reproduction preserves code, stage, subject, `exception_type`,
   package version, and the safe part of `previous`, but excludes payloads,
   credentials, and private host paths.

Until those conditions are demonstrated, the owner remains the boundary named
in the tables. Include `composer show romanfedorskij/message-bus`, supported PHP
version, minimal message/handler declarations, and the reproduction command in
an issue.

## Verify the correction

The application-owned bootstrap below is a placeholder and must be replaced by
the consumer's real file:

```bash
MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus registry:check --format=json

MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus doctor --format=json

MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus delivery:status \
  --delivery-id='delivery:example' --format=json
```

- For `MBR`, `registry:check` must return no error; an intentionally accepted
  `MBR028` remains a warning.
- For `MBC`, `doctor` must validate the registry/runtime plan before producers
  and workers start.
- For `MBD`, inspect retained status first, then verify that a new attempt uses
  the corrected build/artifact and that policy permits retry.
- For `MBCLI`, the repeated command must return its documented success exit code
  without an `error` object; disappearance from a host log alone is not proof.

Do not add secret metadata or raw payloads to a portable diagnostic for
convenience.
