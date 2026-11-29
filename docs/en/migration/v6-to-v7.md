---
doc_id: migration.v6-to-v7
contract_revision: 6
---

# Migrating v6 to v7

V7 is an intentional breaking redesign with no shims for Envelope, Flow, execution strategies, queue rows, or worker internals.

- First classify every message as Query, Request, Command, or Event and move handlers to method-level `#[Handler]`.

- Replace runtime discovery with a compiled artifact and all dispatch/publish variants with the single `dispatch()` method.

- Declare application string-backed enums implementing `WorkerProfileId` and
  `DeliveryPolicyId`. Put `#[Delivery(AppProfile::Default,
  AppPolicy::Default)]` on the exact Command handler method and on each Event
  subscription that must be durable. An Event without the attribute remains
  inline; Query and Request must not declare it. Register the same exact cases
  in `WorkerProfiles` and `DeliveryPolicies`.

- The compiler fingerprints and persists enum class/case/value references; use
  an explicit `DeliveryRoutes` map only for tests or an intentional complete
  override. Rebuild every earlier beta artifact because schema 2 is required.
  Coordinate any worker-profile backed-value change with retained queue data,
  and any policy enum rename/value change with retained policy snapshots.

- Map v6 targets with typed `V6TargetMigration(profile: ..., policy: ...)`.
  There is no independent public lane or delivery mode: a profile identifies
  the durable queue and worker pool, while the policy selects retry,
  idempotency, timing, and policy middleware behavior.

- Replace v6 flow/binding interceptors with global `HandlerMiddlewares`,
  `DeliveryPolicy(middleware: [...])`, and binding-local
  `#[Handler(middleware: [...])]`. The preserved order is global/policy first,
  binding-local second, then the handler; middleware services resolve from the
  same application scope as handlers.

- To migrate without a manual class list, enable
  [Composer directory discovery](../getting-started/composer-directory-discovery.md),
  clear `MBR021`–`MBR028` during build, and use `PrecompiledOnly` in production.

- Perform durable cutover offline: stop producers, drain workers, prove zero running, dry-run the importer, apply v7 schema, import, backfill, and verify.

- After the first v7 acceptance, recovery is forward-only; legacy tables remain read-only until a separate application migration removes them.

- Beta.6 makes persisted codec compatibility fail
  closed. Custom `MessageCodec` implementations must add `codecId()` and
  `compatibilityFingerprint()`. The built-in PHP-native fingerprint moves to
  schema 2 and rejects active serialization/destruction hooks. Stop producers
  and drain pending/running beta.5 native rows before rollout. A blind
  fingerprint rewrite is unsupported: unfinished work which must survive is
  decoded by the application under the old version and republished with a
  reconciliation report before switching decoders. Terminal beta.5 rows remain
  history, not replay sources under beta.6+.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
