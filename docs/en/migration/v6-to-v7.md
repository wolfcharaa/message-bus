---
doc_id: migration.v6-to-v7
contract_revision: 7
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

- Perform durable cutover offline: stop producers, drain workers, prove zero
  running, freeze one cutoff, traverse every importer page in dry-run, apply
  the v7 schema, traverse the same scan in execute mode, reconcile the map and
  deliveries, and only then continue the cutover.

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

## Offline v6 queue import

Keep the legacy table read-only and stop all v6 producers and workers. One
`import()` call handles one bounded page. `nextCursor` is the exact PostgreSQL
`bigint` continuation position: the last examined legacy-row ID, or the input
cursor when a final page is empty. Pass it as
`afterLegacyQueueJobId` even when every row on the page is already mapped. A
mapped prefix therefore cannot starve the tail. `hasMore` is only a hint that
this scan currently has another page, not a stable total.

First traverse the complete dry-run with one immutable `terminalCutoff`:

```php
$cutoff = new DateTimeImmutable('2026-11-30T00:00:00+00:00');
$cursor = null;
$dryRun = [];

do {
    $report = $importer->import(
        terminalCutoff: $cutoff,
        limit: 500,
        execute: false,
        afterLegacyQueueJobId: $cursor,
    );
    $dryRun[] = $report;
    $cursor = $report->nextCursor;
} while ($report->hasMore);
```

Without changing the cutoff, restart the execute scan from `null`, persist the
cursor after each successful page, and resume from that saved value after a
runner restart:

```php
$cursor = null;
$applied = [];

do {
    $report = $importer->import($cutoff, 500, true, $cursor);
    $applied[] = $report;
    $cursor = $report->nextCursor; // persist with the page report
} while ($report->hasMore);
```

Sum `examined`, `imported`, and `alreadyImported` for each phase. In dry-run,
`imported` means rows that would be imported; execute mode creates them. Before
cutover, prove that both scans ended with `hasMore=false`, examined the same
number of eligible rows, and that every imported legacy row has exactly one
entry in `message_bus__legacy_delivery_map` and one corresponding v7 delivery.
A repeated scan must increase only `alreadyImported`, never the map or delivery
count.

An invalid row raises `V6ImportFailed`: its public message contains the safe
legacy ID, while the original cause remains available through `getPrevious()`
for protected diagnostics. Do not expose the original decoder/exception text
in public CLI or JSON output.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
