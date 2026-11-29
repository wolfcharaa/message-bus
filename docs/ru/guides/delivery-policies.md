---
doc_id: guides.delivery-policies
contract_revision: 5
---

# Delivery policies

Durable route выбирает ровно один типизированный worker profile и одну
типизированную immutable policy. Profile идентифицирует очередь/пул, а policy
задаёт attempts, delay, lease, deadline, priority, idempotency и ordered policy
middleware. `BindingId` остаётся идентичностью получателя и не является именем
очереди.

Обычный production route объявляется на точном методе durable handler:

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

`RegistryCompiler` проверяет declaration, включает его в fingerprint, а
`RegistryArtifact` сохраняет. Runtime map строится через
`DeliveryRoutes::fromRegistry($registry)`; `PostgresRuntime::create()` делает
это автоматически, если `routes` не передан. Явный `DeliveryRoutes` остаётся
для tests и осознанных dynamic overrides.

- Attribute ссылается на точные enum class и case: IDE references и static
  analysis заменяют поиск строк по проекту. `DeliveryPolicies` запрещает как
  повтор exact enum ID, так и одинаковые backed values.

- У одной delivery одна policy, потому что attempts, lease, deadline, priority
  и idempotency имеют по одному значению. Несколько policies потребовали бы
  неоднозначных правил merge. Несколько исполняемых поведений образуйте ordered
  middleware, а классификацию ошибок оставляйте `FailureClassifier`.

- `DeliveryPolicy` — immutable configuration, а не strategy service.
  Composition root может получить её значения из framework config/DI, но
  handler attribute ссылается на enum case `DeliveryPolicyId`, а не на concrete
  provider class.

- Resolved policy snapshot вместе с enum class/case/value сохраняется в
  delivery и не меняется от редактирования config. Переименование enum или
  изменение backed value — compatibility change для retained work, а не
  обычный tuning.

- Library сначала распознаёт cancellation, incompatible delivery, явную
  terminal-ошибку и `OutcomeUnknownDeliveryFailure`; затем вызывается не более
  одного application `FailureClassifier`. Outcome-unknown wrapper обходит этот
  classifier и запрещает обычный retry. Остальная неизвестная handler-ошибка
  остаётся retryable в пределах сохранённого budget, а ошибка самого
  classifier становится terminal `classifier_error`.

- `retryLostAttempts` отделён от обычного caught-failure retry и разрешён только для idempotent target с compile-validated resolver/boundary. `RuntimeConfigurationRule` и `PostgresRuntime::create()` проверяют полный route/policy/profile/target plan.

- Retry не обещает exactly-once external effect.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
