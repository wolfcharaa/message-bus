---
doc_id: operations.recovery-and-pruning
contract_revision: 3
---

# Recovery и pruning

Recovery завершает expired exact leases ограниченными batches. Pruning —
отдельная retention-операция, которая удаляет только terminal operational
history старше cutoff; active delivery не удаляется независимо от возраста.

## Семантика recovery report

Один вызов `delivery:recover --limit=<n>` обрабатывает не более одного batch и
выводит следующие JSON fields:

| Поле | Точный смысл |
| --- | --- |
| `examined` | Expired running attempts, выбранные и заблокированные этим вызовом. Rows, уже locked другим recovery pass, пропускаются. |
| `changed` | Выбранные attempts, для которых fenced attempt и delivery transitions всё ещё совпали и были сохранены. После конкурентного изменения значение может быть меньше `examined`. |
| `has_more` | `true`, когда выбранный batch заполнил `limit`. Это сигнал запланировать/проверить следующий pass, а не стабильный count или доказательство наличия ещё одной row. |

PostgreSQL backend упорядочивает expired leases, блокирует один bounded set
через `FOR UPDATE ... SKIP LOCKED` и применяет guarded compare-and-set
transitions. Поэтому параллельные вызовы не завершают один lease дважды. Host
может запретить overlap ради меньшей нагрузки и более простой эксплуатации,
но library correctness не требует запрета overlap.

## Переход lost attempt

Recovery переводит expired attempt в `lost`. Delivery возвращается в
`retry_wait` только если её persisted policy содержит
`retryLostAttempts=true` и persisted attempt budget ещё не исчерпан. Опция
допустима только для idempotent target с validated atomic boundary. Во всех
остальных случаях delivery становится terminal `outcome_unknown`: recovery не
предполагает, что прерванный handler не успел выполнить внешний effect.

## Cadence принадлежит host

Запускайте recovery периодически после schema validation и независимо от
worker polling. Cadence является policy приложения/deployment: после истечения
lease она добавляет до одного scheduling interval перед обнаружением. Выбирайте
её из lease duration и целевого времени реакции, а не из worker poll interval.

Для каждого scheduled run:

1. вызовите один bounded batch;
2. запишите `examined`, `changed` и `has_more`;
3. при `has_more=true` оперативно запланируйте ещё один bounded pass с обычным
   load control;
4. при `has_more=false` вернитесь к регулярной cadence, не предполагая, что
   будущие или одновременно locked expirations больше не появятся.

## Pruning

Используйте
`delivery:prune --terminal-before=<instant> --batch-size=<n> [--execute]`.
Dry-run является default; удаление требует `--execute` и всегда остаётся
bounded. После pruning status/replay возвращают not-found, поэтому приложение
заранее сохраняет необходимую business/audit history до удаления operational
record.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
