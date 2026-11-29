---
doc_id: guides.delivery-policies
contract_revision: 5
---

# Delivery policies

A durable route selects exactly one typed worker profile and one typed immutable
policy. The profile identifies the queue/pool; the policy supplies attempts,
delay, lease, deadline, priority, idempotency, and ordered policy middleware.
`BindingId` remains the recipient identity and is not a queue name.

Declare the normal production route on the exact durable handler method:

```php
enum AppPolicy: string implements DeliveryPolicyId
{
    case Transactional = 'transactional';
}

#[Handler(bindingId: 'command.send-welcome')]
#[Delivery(AppWorkerProfile::Email, AppPolicy::Transactional)]
public function __invoke(SendWelcome $command): void
{
}

$policies = new DeliveryPolicies([
    new DeliveryPolicy(
        AppPolicy::Transactional,
        maxAttempts: 5,
        retryDelaySeconds: 30,
        middleware: [TraceAttempt::class],
    ),
]);
```

`RegistryCompiler` validates and fingerprints the declaration, and
`RegistryArtifact` persists it. Build the runtime map with
`DeliveryRoutes::fromRegistry($registry)`; `PostgresRuntime::create()` does this
automatically when `routes` is omitted. An explicit `DeliveryRoutes` map remains
available for tests and intentional dynamic overrides.

- The attribute references the exact enum class and case, so IDE references and
  static analysis replace project-wide string lookup. `DeliveryPolicies`
  rejects duplicate enum IDs and duplicate backed values.

- One delivery has one policy because attempts, lease, deadline, priority, and
  idempotency are single-valued. Combining multiple policies would require
  ambiguous merge precedence. Compose multiple executable behaviors through
  the ordered middleware list; put failure classification in
  `FailureClassifier`.

- `DeliveryPolicy` is immutable configuration, not a strategy service. The
  composition root may derive its values from framework configuration/DI, but
  the handler attribute references a `DeliveryPolicyId` enum case rather than
  a concrete provider class.

- The resolved policy snapshot, including enum class/case/value, is persisted
  with the delivery and does not change when configuration is edited. Renaming
  that enum or changing its backed value is a retained-work compatibility
  change, not an ordinary tuning edit.

- The library first recognizes cancellation, incompatible delivery, explicit
  terminal failure, and `OutcomeUnknownDeliveryFailure`; at most one
  application `FailureClassifier` runs afterward. The outcome-unknown wrapper
  bypasses that classifier and disables ordinary retry. An unrelated unknown
  handler failure remains retryable within the persisted budget, while a
  classifier failure becomes terminal `classifier_error`.

- `retryLostAttempts` is separate from ordinary caught-failure retry and is valid only for an idempotent target with a compile-validated resolver/boundary. `RuntimeConfigurationRule` and `PostgresRuntime::create()` validate the complete route/policy/profile/target plan.

- Retry does not promise exactly-once external effects.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
