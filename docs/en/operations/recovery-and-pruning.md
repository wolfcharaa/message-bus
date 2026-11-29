---
doc_id: operations.recovery-and-pruning
contract_revision: 3
---

# Recovery and pruning

Recovery settles expired exact leases in bounded batches. Pruning is a
separate retention operation that deletes only terminal operational history
older than a cutoff; an active delivery is never pruned regardless of age.

## Recovery report semantics

One `delivery:recover --limit=<n>` invocation processes at most one batch and
prints the following JSON fields:

| Field | Exact meaning |
| --- | --- |
| `examined` | Expired running attempts selected and locked by this invocation. Rows locked by another recovery pass are skipped. |
| `changed` | Selected attempts whose fenced attempt and delivery transitions both still matched and were settled. It can be smaller than `examined` after a concurrent state change. |
| `has_more` | `true` when the selected batch saturated `limit`. It is a prompt to schedule/check another pass, not a stable count or proof that another row exists. |

The PostgreSQL backend orders expired leases, locks one bounded set with
`FOR UPDATE ... SKIP LOCKED`, and uses guarded compare-and-set transitions.
Concurrent invocations therefore do not settle the same lease twice. A host
may still forbid overlap to reduce load and simplify operations, but overlap
prevention is not required for library correctness.

## Lost-attempt transition

Recovery marks the expired attempt `lost`. The delivery returns to
`retry_wait` only when its persisted policy has `retryLostAttempts=true` and
the persisted attempt budget remains. That option is valid only with an
idempotent target and a validated atomic boundary. In every other case the
delivery becomes terminal `outcome_unknown`; recovery never guesses that an
interrupted handler had no external effect.

## Cadence owned by the host

Run recovery periodically after schema validation and independently of worker
polling. The cadence is application/deployment policy: it adds up to one
scheduling interval after a lease expires before recovery sees it. Choose it
from the accepted lease duration and operational detection target, not from
the worker poll interval.

For each scheduled run:

1. invoke one bounded batch;
2. record `examined`, `changed`, and `has_more`;
3. when `has_more=true`, schedule another bounded pass promptly with normal
   load control;
4. when `has_more=false`, return to the regular cadence rather than assuming
   that future or concurrently locked expirations cannot appear.

## Pruning

Use
`delivery:prune --terminal-before=<instant> --batch-size=<n> [--execute]`.
Dry-run is the default; deletion requires `--execute` and always remains
bounded. After pruning, status and replay return not-found, so applications
must preserve any required business/audit history before retention removes the
operational record.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
