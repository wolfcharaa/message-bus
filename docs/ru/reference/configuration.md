---
doc_id: reference.configuration
contract_revision: 8
---

# Configuration reference

Library не читает environment variables. Host строит registry, service map, routes, context factories, middleware и optional durable runtime явным PHP composition.

- Orchestration-only требует registry, handlers и routes.

- Durable требует `#[Delivery(profileEnum, policyEnum)]` на каждом Command
  handler и только на тех Event subscriptions, которым нужна durable доставка.
  Event subscriptions без attribute выполняются inline. Также добавляются
  backend, `DeliveryPolicies`, `WorkerProfiles`, worker control и observer по
  необходимости. Стандартные codecs и routes `PostgresRuntime` выводит из
  compiled registry.

- Явный `DeliveryRoutes` передаётся только для tests либо осознанного dynamic
  override. Он полностью заменяет attribute-derived routes и валидируется до
  создания PostgreSQL runtime.

- Handler execution последовательно объединяет global middleware objects,
  class references durable policy и классы из
  `#[Handler(middleware: [...])]`. References разрешаются через application
  scope handlers.

- Unknown handler, context factory, route, codec, enum case policy или enum case
  worker profile блокирует constructor/bootstrap. Backed values policies и
  profiles должны быть непустыми и уникальными в своих registries.

- Для быстрого старта `ComposerDirectoryClassSource::fromComposerJson()` читает
  только root production `psr-4`, `classmap` и `exclude-from-classmap`.
  Подключение и обязательный explicit path описаны в
  [Composer discovery](../getting-started/composer-directory-discovery.md).

- Host, уже использующий `romanfedorskij/class-discovery`, может передать
  explicit `DescribedDiscoverySource` через `ClassDiscoveryRegistrySource`.
  Bridge выбирает кандидатов MessageBus, но registry artifact, refresh policy,
  locking и validation по-прежнему принадлежат MessageBus.

- Host явно выбирает `RegistryRefreshPolicy`: `PrecompiledOnly` для production
  без source и `WhenStale` для dev с refreshable source. Библиотека не читает
  `APP_ENV` сама и не пересобирает реестр внутри dispatch.

- Передавайте `PayloadLimits` в `MessageCodecs`, если host должен ограничить
  encoded bytes или JSON/native decode depth. Нулевой maximum bytes/native depth
  сохраняет compatibility default: application не ограничивает bytes, а
  `unserialize` использует default PHP depth. Дополнительные shape/count limits
  custom parser остаются ответственностью codec application. Превышение
  глубины встроенного JSON/native codec создаёт `PayloadDepthExceeded` до
  конструирования message; выбирайте оба лимита по измеренным production
  payload, не принимая неограниченный input.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
