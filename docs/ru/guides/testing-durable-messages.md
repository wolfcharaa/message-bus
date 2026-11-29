---
doc_id: guides.testing-durable-messages
contract_revision: 2
---

# Тестирование durable messages

In-memory adapter даёт deterministic acceptance/worker assertions, но намеренно теряет данные при завершении процесса.

- Проверяйте Command receipt до ручного `runOnce()` и terminal status после него.

- Не подменяйте durable routing на inline в tests. Соберите тот же типизированный
  контракт `#[Delivery]`, `DeliveryPolicies` и `WorkerProfiles` с
  `InMemoryDeliveryBackend`, проверьте acceptance, затем вызовите `runOnce()` с
  выбранным profile. Event является inline только при отсутствии `#[Delivery]`
  на его handler — так же, как в production.

- PostgreSQL transaction, CAS и process guarantees проверяйте integration/process suites, не double-ом.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
