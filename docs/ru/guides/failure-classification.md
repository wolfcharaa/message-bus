---
doc_id: guides.failure-classification
contract_revision: 2
---

# Классификация ошибок handler

`FailureClassifier` определяет, может ли worker повторить attempt после
исключения handler. Он не заменяет `DeliveryPolicy`: classifier выбирает
категорию, а policy ограничивает число attempts, задержки и общий срок.

Без application classifier неизвестный `Throwable` получает
`FailureCategory::Retryable`. Поэтому приложение обязано явно классифицировать
validation/authorization ошибки и особенно внимательно проверить handlers с
внешними side effects.

## Реализация и регистрация

Полный исполняемый пример находится в
[`examples/failure-classifier/run.php`](../../../examples/failure-classifier/run.php).
Минимальный classifier возвращает категорию только для известных ошибок и
`null` для documented retryable fallback:

```php
use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\Delivery\FailureClassifier;

final readonly class AppFailureClassifier implements FailureClassifier
{
    public function classify(\Throwable $failure): ?FailureCategory
    {
        return match (true) {
            $failure instanceof ValidationFailed => FailureCategory::Terminal,
            $failure instanceof RemoteServiceUnavailable => FailureCategory::Retryable,
            default => null,
        };
    }
}
```

Передайте chain в ту же process-local композицию, которая создаёт worker:

```php
use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresRuntime;
use Wolfcharaa\MessageBus\Delivery\FailureClassifiers;

$runtime = PostgresRuntime::create(
    pdo: $pdo,
    registry: $registry,
    handlers: $handlers,
    policies: $policies,
    profiles: $profiles,
    failureClassifiers: new FailureClassifiers(new AppFailureClassifier()),
);
```

Classifier application-owned и не должен выполнять I/O. Если он сам бросает
исключение, attempt сохраняется как `classifier_error`; исходная handler ошибка
остаётся related failure и передаётся в `RuntimeFailureSink`.

## Результат внешней мутации неизвестен

Если handler уже начал внешнюю мутацию, но timeout или разрыв соединения не
позволяет установить её результат, бросайте public built-in wrapper, а не
повторяйте одну safety-классификацию в каждом приложении:

```php
use Wolfcharaa\MessageBus\Exception\OutcomeUnknownDeliveryFailure;

try {
    $gateway->post($request);
} catch (\Throwable $cause) {
    throw new OutcomeUnknownDeliveryFailure($cause);
}
```

Используйте wrapper только после того, как effect уже мог произойти. Его
фиксированное публичное сообщение не раскрывает текст remote exception;
`getPrevious()` сохраняет исходную причину для process-local
`RuntimeFailureSink`. Built-in classifier worker выбирает
`FailureCategory::OutcomeUnknown` до вызова application classifier. Backend
сохраняет terminal `outcome_unknown`, поэтому обычный retry не планируется,
даже если в delivery policy остались attempts. Последующий operator replay —
отдельное явно idempotent действие.

## Границы безопасности повторов

| Ситуация | Категория/действие |
| --- | --- |
| Ошибка входных данных, которую повтор не исправит | `Terminal` |
| Временная ошибка до подтверждённого внешнего эффекта | `Retryable` в пределах policy |
| Несовместимый persisted payload/target | Встроенный `Incompatible`; application classifier не вызывается |
| Cancellation | Встроенный `Cancelled` |
| Timeout/disconnect после возможного внешнего POST | Бросьте `OutcomeUnknownDeliveryFailure`; application classifier не вызывается |
| Потеря lease/process | `outcome_unknown`; `retryLostAttempts` требует доказанной idempotency boundary |

Classifier не делает внешний HTTP, email или платёж exactly-once. Stable key
должен пройти через durable message и удалённый сервис, а неопределённый outcome
не должен превращаться в глобальный retry.

Проверка примера:

```bash
php vendor/romanfedorskij/message-bus/examples/failure-classifier/run.php
# terminal,retryable,classifier_error,outcome_unknown
```

Для retained результата используйте `FailureDiagnostic`, runtime events и
[справочник диагностик](../reference/diagnostics.md), не произвольный текст
исключения.
