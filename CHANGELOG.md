# Changelog

## 7.1.0 — 2026-12-01

- Promoted the tested `7.1.0-alpha.1` Class Discovery bridge to a stable minor
  release without public API changes. Development and integration tooling now
  consume the stable `romanfedorskij/class-discovery:^1.0` contract.

## 7.1.0-alpha.1 — 2026-12-01

- Added the optional `ClassDiscoveryRegistrySource` bridge for
  `romanfedorskij/class-discovery:^1.0.0-alpha.2`. It selects Message implementations
  and effective `#[Handler]` methods, exposes lightweight source descriptions
  to the existing `WhenStale` artifact policy, and reports safe `MBR031`
  diagnostics while preserving the original discovery failure as `previous`.
- Added framework-neutral deferred diagnostic messages and packaged English
  and Russian catalogs for all 59 stable `MBR`, `MBC`, `MBD`, and `MBCLI`
  codes. Translation is explicitly presentation-only: canonical machine,
  persisted, event, fingerprint, and protected-cause contracts remain
  unchanged. Paired guides document Symfony and Spiral integration.

## 7.0.1 — 2026-12-01

- Made every library diagnostic actionable at the point of failure: registry,
  runtime, retained status, and CLI output now share safe typed owner, cause,
  remediation, verification, and retry guidance while preserving schema-1
  retained JSON and frozen CLI error fields. Human-readable output renders each
  fact once, duplicate durable names identify both owners and available source
  paths, and promoted configuration exceptions explain the first complete
  correction without embedding the full list repeatedly. Paired troubleshooting
  guides map every stable code, and paired example catalogs show incorrect and
  corrected fragments plus a verification path for all 58 codes.

## 7.0.0 — 2026-11-30

- Froze the complete beta.9 public API and persisted/CLI identifiers as the
  stable 7.0 compatibility baseline, including backed-enum values. CI now
  rejects removals, signature changes, enum-value changes, and incompatible
  catalog edits against that immutable baseline.

## 7.0.0-beta.9 — 2026-11-30

- Replaced the non-inherited durable Composer-script instruction with the exact
  installed vendor example command, its PostgreSQL inputs, and observable JSON
  result in both locales; the archive gate now replays that command and verifies
  the complete durable outcome from a clean no-dev consumer.
- Added a copyable PostgreSQL schema installation path in RU/EN with separate
  deploy/runtime roles, host-owned `migrate()` sequencing, catalog validation,
  minimum runtime grants, and an explicit no-DDL runtime boundary.

## 7.0.0-beta.8 — 2026-11-30

- Expanded all six advanced SPI guides in RU/EN into complete choose,
  implement/place, register, invoke, observe, and verify journeys for custom
  contexts, durable backends, metadata, atomic idempotency, runtime observers,
  and durable-message testing.
- Defined bounded recovery report and scheduling semantics in both locales,
  including `examined`/`changed`, the saturating `has_more` hint, safe lost
  attempt transitions, host-owned cadence, and the `SKIP LOCKED` overlap
  boundary; PostgreSQL integration coverage now locks those results down.
- Marked the shared in-memory idempotency example as an intentionally
  incomplete replay-only test fake and added complete RU/EN adapter journeys
  for intent conflicts, transactional rollback/retry, retention, and the
  packaged disposable-state conformance runner.
- Added public `OutcomeUnknownDeliveryFailure`: handlers can now retain an
  ambiguous external-mutation cause while the built-in worker classifier
  settles the delivery as `outcome_unknown` without invoking the application
  classifier or scheduling an ordinary retry.
- Added stable PostgreSQL-`bigint` cursor pagination to the offline v6 importer
  so dry-run and execute scans reach the tail beyond already mapped rows,
  remain restartable and idempotent, and expose only a safe row wrapper while
  retaining the protected original failure as `previous`.
- Added a package-root `AGENTS.md` that routes consumer agents to the bundled
  integration skill, locale documentation, examples, diagnostics, public API,
  preflight, and migration guidance. The distribution check now proves that
  this navigation is present and valid in the installed Composer archive.

## 7.0.0-beta.7 — 2026-11-29

- Extended `doctor` into a fail-closed release preflight: it can verify the
  expected application build ID and validates registry-derived routes against
  the exact profile, policy, and idempotency catalogs before producers or
  workers start.
- Added application-owned `PayloadLimits` for encoded byte size and JSON/native
  decode depth, with typed `PayloadSizeExceeded` and `PayloadDepthExceeded`
  failures raised before durable acceptance or message construction. Depth
  failures retain the parser cause without leaking native parser warnings.
- Added deterministic supervisor lifecycle coverage for graceful reap,
  cancellation, TERM-to-KILL escalation, and unreaped children; a supervisor
  now reports `failed` and throws instead of declaring an unreaped child cleanly
  stopped.
- Made the orchestration and codec/upcaster examples self-contained, added a
  complete `FailureClassifier` example and bilingual guide, and made every
  documentation page reachable from locale indexes.
- Replaced the ambiguous beta.5 native-payload “migration” wording with a
  concrete stop, drain, republish, reconcile, and cutover contract that forbids
  rewriting persisted compatibility fingerprints.
- Tightened generated API quality by requiring a summary for every public
  symbol and corrected constructor signatures, while making the distribution
  checker use the active Composer/PHP toolchain instead of fixed system paths.

## 7.0.0-beta.6 — 2026-11-29

- Made persisted codec compatibility fail closed before decoder invocation:
  stored codec IDs and object-graph fingerprints must exactly match the
  registered message/version decoder, with typed actionable mismatch errors
  retained as terminal `MBD101` worker failures.
- Strengthened PHP-native graph fingerprints to schema 2 with class metadata,
  property declaring class, visibility, readonly/nullability/default details,
  concrete-type validation, and rejection of active serialization/destruction
  hooks.
- Extended the `MessageCodec` SPI with explicit codec identity and optional
  compatibility fingerprint contracts, corrected the upcaster continuity
  claim, and documented the required beta.5 native-row drain or migration.
- Corrected the `FailureClassifiers` public summary to match its documented
  retryable fallback behavior.
- Made public-API generation scan the current source tree so newly declared
  symbols cannot be omitted by a stale Composer class map.

## 7.0.0-beta.5 — 2026-11-29

- Added a read-only `doctor` preflight command with package version, registry
  artifact identity, message/handler role counts, registered delivery catalogs,
  schema state, optional adapter availability, and live worker build/fingerprint
  compatibility.
- Centralized the package release identity used by Symfony Console, PostgreSQL
  migration provenance, archive construction, and CI; tag builds now reject a
  version mismatch before publication.
- Corrected `MBR021` to require `composer/class-map-generator` in the registry
  compilation environment without incorrectly prescribing `--dev` for builds
  which compile after `composer install --no-dev`.
- Clarified that multi-class files are scanned for precise diagnostics but are
  rejected when they violate strict production PSR-4 layout.
- Made an absent registry artifact a controlled CLI failure without an
  additional PHP filesystem warning.
- Covered every executable error throw in the portable runtime suite, including
  missing Command recipients, DI failure preservation after lease loss,
  registry-lock refusal, unavailable process extensions, and fork-settlement
  failure; `composer test:coverage` now prevents regressions in throw coverage.
- Replaced unreachable duplicate guards with composition-time invariants for
  durable runtimes and typed delivery/worker identifiers.

## 7.0.0-beta.4 — 2026-11-29

- Added method-level `#[Delivery(profile, policy)]` with application-owned
  string-backed `WorkerProfileId` and `DeliveryPolicyId` enums, compiled exact
  enum class/case/value references into registry artifacts, and derived
  production routes with `DeliveryRoutes::fromRegistry()` without directory
  scanning or runtime attribute reflection.
- Made every Command durable, made an Event inline only when its handler omits
  `#[Delivery]`, and removed the ambiguous delivery mode and test-inline
  outcome from the beta API.
- Made one worker profile the single public identity of a durable queue and
  its worker pool, added validated `WorkerProfiles`, and added `MBC013` for an
  exact route profile that is not registered at startup.
- Replaced string policy names with exact enum cases, kept one policy per
  delivery, and retained middleware composition for multiple cross-cutting
  behaviors.
- Made `PostgresRuntime::create()` derive routes by default, validate the full
  route/policy/idempotency plan, and expose the canonical registry and resolved
  routes; explicit maps remain available for tests and dynamic overrides.
- Added actionable diagnostics `MBC009`–`MBC013` for missing, duplicate,
  synchronous-role, and invalid delivery declarations while preserving the
  original attribute exception as `previous`.
- Changed the beta `PostgresRuntime::create()` parameter order to accept
  required `DeliveryPolicies` and `WorkerProfiles` before optional
  `DeliveryRoutes`; named-argument callers can remove `routes` when adopting
  attribute-derived routing.
- Made composition, codec, idempotency, replay, worker-control, schema, and
  migration failures name the exact message, binding, target, delivery,
  migration, catalog area, expected state, and observed state involved.
- Added exact-message negative-path contracts for middleware resolution,
  registry artifacts, bus composition, codecs, in-memory replay, public value
  objects, PostgreSQL transaction boundaries, schema drift, and the v6 importer.
- Raised executable error-path coverage to 94.9%, including malformed delivery
  metadata, typed policy lookup, worker identity, and heartbeat/lease safety
  failures with exact messages and preserved settlement diagnostics.
- Continued to rethrow application and DI-container failures unchanged while
  retaining original causes in the documented aggregate and migration errors.

## 7.0.0-beta.3 — 2026-11-28

- Restored the handler interceptor model as one deterministic chain: global
  middleware, persisted durable-policy middleware, handler-local attribute
  middleware, then the handler.
- Added `#[Handler(middleware: [...])]`, persisted middleware references in
  registry artifacts and PostgreSQL delivery-policy snapshots, and diagnostic
  `MBR030` for an invalid local middleware class.
- Resolved policy/local middleware through the handler application scope while
  preserving exact DI container failures; durable resolution failures are
  settled and reported at `handler_resolution`.
- Added focused inline, durable, Event-subscription, ordering, artifact,
  PostgreSQL, and DI-failure tests plus paired RU/EN integration documentation.
- Replaced the PSR-3 test double with a PHPUnit-generated interface stub so the
  PHP 8.3 prefer-lowest lane supports `psr/log` 1.x without weakening the
  `psr/log` 3.x contract.

## 7.0.0-beta.2 — 2026-11-28

- Added optional `composer/class-map-generator` directory discovery for root
  production PSR-4/classmap mappings, with exact source paths and diagnostics
  `MBR021`–`MBR028` for dependency, mapping, parser, duplicate, PSR-4, casing,
  and empty-scan failures.
- Preserved scanner, autoload/DI, and attribute failures as the `previous`
  exception of `InvalidMessageBusConfiguration` instead of replacing their
  cause with a library-only error.
- Added opt-in bootstrap refresh policies: locked atomic `WhenStale` for
  development and scan-free `PrecompiledOnly` for production, with no stale
  fallback after a failed rebuild.
- Added paired RU/EN setup and diagnostic documentation, an executable example,
  and scenario/concurrency tests for every new diagnostic and refresh state.
- Added optional stable Command `bindingId` values so applications can own
  durable target names without rewriting the compiled registry; invalid role
  placement is reported as `MBR029`.
- Added a PSR-11 handler resolver that preserves container/autowiring
  exceptions, plus registry-derived JSON/PHP-native codec construction.
- Added `PostgresRuntime::create()` as the cohesive process-local PostgreSQL
  composition and methods for registering MessageBus commands in an existing
  Symfony Console application.
- Updated the packaged durable example, paired integration/reference docs,
  public API manifest, and consumer integration skill for the shorter path.

## 7.0.0-beta.1 — 2026-11-27

- Made built-in registry, runtime-configuration, runtime-failure, and CLI error
  messages self-contained with stable codes and exact failure locations while
  continuing to redact arbitrary exception text from portable diagnostics.
- Added a complete paired RU/EN reference for all 44 diagnostic codes and
  compatibility checks that prevent either edition from omitting a code.
- Kept previously persisted schema-1 failure descriptors readable after the
  expanded canonical summaries.
- Added direct, catalog-locked scenarios for all 44 diagnostic codes, including
  exact subjects, expected and actual states, stage/cause preservation, and
  secret redaction assertions.
- Preserved durable acceptance stages in dispatch failures and reported
  variadic handler parameters without hiding that they are also optional.
- Added a paired diagnostic troubleshooting path, expanded the bundled
  integration skill with code-directed failure triage, and enabled `llm/skills`
  in the development toolchain.

## 7.0.0-alpha.1 — 2026-11-23

- Replaced the v6 multi-path API with one generic `dispatch()` and four exact
  message roles.
- Replaced runtime discovery with a deterministic compiled registry artifact.
- Added per-target durable delivery, fenced attempts, cancellation, recovery,
  replay, bounded pruning, worker control, and atomic idempotency boundaries.
- Added immutable PostgreSQL migrations and an offline v6 importer; no
  dual-write or automatic startup DDL is provided.
- Added a single PCNTL parent/child worker model, typed runtime observation, and
  optional Symfony Console and PSR-3 adapters.
- Established a source-derived public API manifest, paired RU/EN documentation,
  executable examples, controlled Composer archive, and opt-in integration skill.

This is a breaking major release. See
[RU migration](docs/ru/migration/v6-to-v7.md) or
[English migration](docs/en/migration/v6-to-v7.md). Historical v4–v6 notes
remain in the corresponding v6 tags.
