---
doc_id: migration.v6-to-v7
contract_revision: 7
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

- Durable cutover выполняется offline: остановить producers, drain workers,
  доказать zero running, зафиксировать один cutoff, пройти все страницы
  importer в dry-run, применить v7 schema, пройти те же страницы в execute,
  сверить map/deliveries и только затем продолжить cutover.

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

## Offline-import очереди v6

Legacy-таблица должна оставаться read-only, а producers и workers v6 —
остановленными. Один запуск `import()` обрабатывает только ограниченную
страницу. `nextCursor` — точная `bigint` continuation position: ID последней
рассмотренной legacy-row либо входной cursor для пустой финальной страницы.
Передавайте его в `afterLegacyQueueJobId`, даже когда вся страница уже была
сопоставлена. Поэтому mapped prefix не блокирует хвост. `hasMore` — только
подсказка, что в этом scan доступна следующая страница, а не стабильный total.

Сначала полностью пройдите dry-run с одним неизменным `terminalCutoff`:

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

Не меняя cutoff, начните execute-scan снова с `null`, сохраняйте cursor после
каждой успешно завершённой страницы и при рестарте продолжайте с последнего
сохранённого значения:

```php
$cursor = null;
$applied = [];

do {
    $report = $importer->import($cutoff, 500, true, $cursor);
    $applied[] = $report;
    $cursor = $report->nextCursor; // сохранить вместе с отчётом страницы
} while ($report->hasMore);
```

Для каждой фазы суммируйте `examined`, `imported` и `alreadyImported`.
В dry-run `imported` означает rows, которые будут импортированы; execute
создаёт их фактически. Перед cutover докажите, что обе фазы завершились с
`hasMore=false`, число рассмотренных eligible rows совпадает, а каждая
импортированная legacy-row имеет ровно одну запись в
`message_bus__legacy_delivery_map` и ровно одну соответствующую v7 delivery.
Повторный scan должен увеличить только `alreadyImported`, не map или delivery
count.

Некорректная row вызывает `V6ImportFailed`: публичное сообщение содержит
безопасный legacy ID, а исходная причина доступна через `getPrevious()` только
для защищённой диагностики. Не выводите сообщение исходного decoder/exception
в публичный CLI или JSON.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
