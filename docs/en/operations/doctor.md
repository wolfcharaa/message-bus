---
doc_id: operations.doctor
contract_revision: 2
---

# Preflight with `doctor`

`doctor` is a read-only check of one deployed registry artifact and the runtime
topology supplied by the application. It never compiles, scans source files,
applies migrations, or changes worker state.

## Registration

Pass the same catalogs and adapters used by the runtime to the existing Symfony
Console application:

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

`artifactPath`, `DeliveryPolicies`, and `WorkerProfiles` are required. When
`PostgresSchemaManager` or `WorkerControlOperations` is omitted, its section is
`not_configured`; the library does not search for it in the DI container.
`expectedApplicationBuildId` is required for a release gate: without it the
artifact can be checked for integrity but cannot be tied to the desired
release, so overall status is `warn`. Pass the same `IdempotencyRuntime` used by
`PostgresRuntime::create()`; otherwise an idempotent route correctly fails
preflight with `MBC005`.

For a pre-start check, omit `control`: the worker section is `not_configured`
while every other gate remains blocking. For a live check, pass
`WorkerControlOperations`; absent/stale workers produce `warn`, while a
build/fingerprint mismatch produces `fail`.

```bash
php bin/console doctor --format=json
```

## What the result proves

- `library.version` is the package version which is actually running;
- `registry` contains the path, fingerprint, content hash, application build ID,
  requested build ID and verification status, plus message/handler binding
  counts by role;
- `runtime_configuration` validates the complete `DeliveryRoutes` plan against
  supplied policies, profiles, and idempotency runtime using `MBC` diagnostics;
- `delivery` lists exact enum references for registered profiles and policies;
- `schema_state` validates the migration manifest and database catalog when the
  schema adapter is configured;
- `optional_adapters` reports PostgreSQL, PCNTL, POSIX, Composer parser, and
  Symfony Console availability without turning an absent optional capability
  into a failure;
- `workers` reports live status and exact worker `build_id` or
  `registry_fingerprint` differences from the deployed artifact.

Pass `RegistryArtifact::$applicationBuildId` to the worker supervisor as
`buildId`, and `CompiledRegistry::$fingerprint` as `registryHash`. Otherwise
`doctor` names the worker, field, expected value, and actual value before exiting
with 2.

Exit code `0` means there is no blocking failure. Overall `status: warn` is used
when the desired build ID was omitted, live workers are absent/stale, or the
artifact has no build ID; `ready` remains `true`. Exit code `2` with
`ready: false` means a missing/corrupt artifact, schema/backend failure, or a
desired-build/runtime-plan/worker identity mismatch. A nested `MBCLI`
error includes stage, subject, and exception type without exposing an arbitrary
exception message which may contain credentials.

A release gate must require both exit code `0` and overall `status: pass`.
`warn` is useful operator evidence but does not prove the complete release
identity/topology contract.
