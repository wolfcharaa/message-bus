---
doc_id: migration.v6-to-v7
contract_revision: 6
---

# Миграция v6 → v7

V7 — intentional breaking redesign без shims для Envelope, Flow, execution strategies, queue rows и worker internals.

- Сначала классифицируйте каждый message как Query, Request, Command либо Event и перенесите handlers на method `#[Handler]`.

- Замените runtime discovery на compiled artifact, public dispatch/publish paths — на единый `dispatch()`.

- Объявите application string-backed enums, реализующие `WorkerProfileId` и
  `DeliveryPolicyId`. Поместите `#[Delivery(AppProfile::Default,
  AppPolicy::Default)]` на точный Command handler method и на каждую Event
  subscription, которая должна быть durable. Event без attribute остаётся
  inline; Query и Request не должны объявлять его. Зарегистрируйте те же exact
  cases в `WorkerProfiles` и `DeliveryPolicies`.

- Compiler включает enum class/case/value references в fingerprint и artifact;
  explicit `DeliveryRoutes` используйте только для tests либо осознанного
  полного override. Все предыдущие beta artifacts нужно пересобрать: требуется
  schema 2. Изменение backed value worker profile согласуйте с retained queue
  data, а переименование/value policy enum — с retained policy snapshots.

- Сопоставляйте v6 targets через typed
  `V6TargetMigration(profile: ..., policy: ...)`. Отдельных public lane и
  delivery mode больше нет: profile идентифицирует durable queue и worker pool,
  policy выбирает retry, idempotency, timing и policy middleware behavior.

- Замените v6 flow/binding interceptors на global `HandlerMiddlewares`,
  `DeliveryPolicy(middleware: [...])` и локальные
  `#[Handler(middleware: [...])]`. Сохраняется порядок global/policy, затем
  binding-local и handler; middleware services разрешаются из того же
  application scope, что и handlers.

- Для перехода без ручного списка классов подключите
  [Composer directory discovery](../getting-started/composer-directory-discovery.md),
  устраните `MBR021`–`MBR028` на build stage и используйте
  `PrecompiledOnly` в production.

- Durable cutover выполняется offline: остановить producers, drain workers, доказать zero running, dry-run importer, применить v7 schema, import/backfill/verify.

- После первой v7 acceptance rollback только forward; legacy tables остаются read-only до отдельной application migration.

- Beta.6 переводит persisted codec compatibility в fail-closed
  режим. Custom implementations `MessageCodec` должны добавить `codecId()` и
  `compatibilityFingerprint()`. Встроенный PHP-native fingerprint переходит на
  schema 2 и отклоняет активные serialization/destruction hooks. Перед rollout
  остановите producers и drain pending/running beta.5 native rows. Blind
  fingerprint rewrite не поддерживается: незавершённую работу, которую нужно
  сохранить, application декодирует старой версией и republish с reconciliation
  report до переключения decoder. Terminal beta.5 rows остаются историей, но не
  replay source под beta.6+.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
