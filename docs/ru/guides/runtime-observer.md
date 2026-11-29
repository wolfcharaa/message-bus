---
doc_id: guides.runtime-observer
contract_revision: 5
---

# Runtime observer

Используйте `PsrLogRuntimeObserver`, когда достаточно structured PSR-3 logs.
Реализуйте `RuntimeObserver` только для другого metrics/trace/event adapter.
Portable events типизированы и redacted: они намеренно не содержат payload,
credentials, raw exception messages или traces.

Отдельный `RuntimeFailureSink` нужен только когда process-local trusted logger
должен получить исходный `Throwable`. Это не portable event stream.
`ObserverFailureSink` является последним emergency channel для ошибок обоих
adapters.

## Реализация и размещение observer

Храните adapter в application infrastructure. Используйте normalized typed
fields и не восстанавливайте business payload:

```php
use Wolfcharaa\MessageBus\Observability\RuntimeEvent;
use Wolfcharaa\MessageBus\Observability\RuntimeObserver;

final readonly class MetricsObserver implements RuntimeObserver
{
    public function __construct(private Metrics $metrics) {}

    public function observe(RuntimeEvent $event): void
    {
        $this->metrics->increment(
            'message_bus_' . $event->type->value,
            ['severity' => $event->severity()->value],
        );
    }
}
```

Observer выполняется синхронно на dispatch/worker path, поэтому работа должна
быть bounded и non-blocking. Runtime оборачивает его best-effort boundary:
ошибка observer передаётся в `ObserverFailureSink` и не меняет message result
или delivery outcome. Если emergency sink тоже падает, последняя ошибка
подавляется на documented final drop boundary.

## Регистрация всех execution paths

Передайте один observer и sinks в composition producer и worker.
`PostgresRuntime::create()` подключает их к обоим paths:

```php
$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    observer: new PsrLogRuntimeObserver($logger),
    runtimeFailureSink: new PsrLogRuntimeFailureSink($logger),
    observerFailureSink: $emergencySink,
);
```

`NullRuntimeObserver`, `NullRuntimeFailureSink` и
`NullObserverFailureSink` — явные opt-outs. При manual composition передайте
observer одновременно в `DefaultMessageBus` и `DeliveryWorkerRuntime`, иначе
одна сторона lifecycle останется невидимой.

## Семантика events и failures

- Success/lifecycle events содержат versioned typed fields message, delivery,
  attempt, target, worker/profile, duration и outcome, когда они обязательны
  для данного event type.
- Failure events сохраняют stable `MBD` code/stage, failure class, safe summary,
  category и non-secret fingerprint. По code определяется boundary.
- `PsrLogRuntimeFailureSink` помещает точный process-local exception object в
  PSR-3 context key `exception`; соответствующий portable `RuntimeEvent`
  остаётся redacted.
- Синхронные DI/handler failures повторно бросаются тем же object, когда это
  допускает public contract. `CleanupFailed` и `DeliverySettlementFailed`
  сохраняют обе ошибки в named properties при отказе двух boundaries.

## Вызов, наблюдение и проверка

Общий observer example записывает полный lifecycle inline dispatch:

```bash
php vendor/romanfedorskij/message-bus/examples/observer/run.php
# dispatch_started,dispatch_completed
```

В adapter tests дополнительно вызовите handler failure и проверьте, что safe
event содержит `MBD105`/`handler_execution` без exception message, а trusted
failure sink получает тот же throwable object. В отдельных tests заставьте
observer, runtime sink и emergency sink бросить исключения и докажите, что ни
одно из них не заменяет primary handler/DI/settlement outcome.

Точные fields перечислены в
[справочнике runtime events](../reference/runtime-events.md), а signatures — в
[публичном API](../reference/public-api.md); source остаётся нормативным.
