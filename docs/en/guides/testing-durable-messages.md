---
doc_id: guides.testing-durable-messages
contract_revision: 2
---

# Testing durable messages

The in-memory adapter provides deterministic acceptance and worker assertions but intentionally loses all state on process exit.

- Assert the Command receipt before manual `runOnce()` and terminal status afterwards.

- Do not change durable routing to inline in tests. Compose the same typed
  `#[Delivery]`, `DeliveryPolicies`, and `WorkerProfiles` contract with
  `InMemoryDeliveryBackend`, assert acceptance, then call `runOnce()` with the
  selected profile. An Event is inline only when its handler has no
  `#[Delivery]`, exactly as in production.

- Verify PostgreSQL transaction, CAS, and process guarantees in integration/process suites, not with the double.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
