---
doc_id: guides.codecs-and-upcasters
contract_revision: 4
---

# Codecs и upcasters

Codec отвечает за exact bytes и compatibility identity одной сохранённой
версии payload. Durable boundary находится в `MessageCodecs`: registry выбирает
decoder по message name/version, затем проверяет сохранённые codec ID и
compatibility fingerprint до передачи bytes в decoder.

- Для текущих JSON и ограниченных PHP-native messages используйте
  `MessageCodecs::fromRegistry()`. Каждый `MessageCodec` публикует `codecId()` и
  `compatibilityFingerprint()`; custom implementation должна возвращать тот же
  codec ID, который объявлен в `#[Payload]`. Fingerprint должен быть `null`,
  если дополнительный graph не сохраняется, либо lowercase SHA-256 digest.

- Несовпадение выбрасывает `PayloadCodecMismatch` либо
  `PayloadObjectGraphMismatch` до вызова decoder. Настроенный byte boundary
  выбрасывает `PayloadSizeExceeded`, а граница глубины встроенного JSON или
  PHP-native codec — `PayloadDepthExceeded`. Worker сохраняет каждую из них как
  terminal incompatible `MBD101`, handler не вызывается. Exceptions называют
  сохранённые message name, version, codec и нарушенную границу, но не включают
  payload bytes. Depth failure сохраняет исходный `JsonException` либо native
  parser `ErrorException` в цепочке previous; native parser warnings не выходят
  в error handler приложения.

- Для каждой retained name/version регистрируйте отдельный decoder. Например,
  [`examples/codec-upcast/run.php`](../../../examples/codec-upcast/run.php)
  регистрирует `UpcastingJsonMessageCodec` для version 1 и декодирует
  `EncodedPayload` через `MessageCodecs`. Порядок upcasters задаёт
  application: library не выводит и не проверяет `from`/`to` versions. Перед
  изменением списка или удалением upcaster докажите отсутствие соответствующих
  retained records.

## Полный путь custom codec

Custom codec нужен, только когда JSON и passive PHP-native не подходят. Один
объект реализует encode/decode для одной версии, публикует persisted ID и
стабильный fingerprint собственного structural contract:

```php
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Codec\MessageCodec;
use Wolfcharaa\MessageBus\Codec\PayloadLimits;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Message;

#[MessageName('customer.import')]
#[Payload(version: 1, codec: 'customer-json')]
final readonly class ImportCustomer implements Command
{
    public function __construct(public string $customerId) {}
}

/** @implements MessageCodec<ImportCustomer> */
final readonly class ImportCustomerCodec implements MessageCodec
{
    public function codecId(): string { return 'customer-json'; }

    public function compatibilityFingerprint(): string
    {
        return hash('sha256', 'import-customer/v1:{customerId:string}');
    }

    public function encode(Message $message): string
    {
        if (!$message instanceof ImportCustomer) {
            throw new \InvalidArgumentException('Unexpected message type.');
        }

        return json_encode(['customerId' => $message->customerId], JSON_THROW_ON_ERROR);
    }

    public function decode(string $payload): Message
    {
        $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['customerId'] ?? null)) {
            throw new \UnexpectedValueException('Invalid ImportCustomer payload.');
        }

        return new ImportCustomer($data['customerId']);
    }
}
```

Регистрация должна содержать encoder по class и decoder по exact name/version:

```php
$codec = new ImportCustomerCodec();
$codecs = new MessageCodecs(
    [ImportCustomer::class => $codec],
    ['customer.import' => [1 => $codec]],
    new PayloadLimits(maximumBytes: 262_144, maximumJsonDepth: 32),
);
```

Проверяйте roundtrip и два отрицательных случая: другой persisted codec ID и
другой fingerprint должны выбрасывать mismatch до `decode()` custom codec.
`PayloadLimits` проверяет bytes для любого codec; custom implementation сама
владеет parser-specific depth/count limits.

- Встроенный PHP-native graph — allowlist и compatibility boundary для
  доверенного внутреннего persistence, а не безопасный формат публичного
  ввода. Fingerprint schema 2 включает class metadata, declaring class,
  visibility, readonly state, nullable type, default и concrete implementations
  свойств. Классы с `Serializable`, `__serialize`, `__unserialize`, `__sleep`,
  `__wakeup` либо `__destruct` отклоняются; используйте JSON или application-owned
  custom codec.

- Native fingerprints schema 2 намеренно отличаются от beta.5. Поддерживаемый
  package-путь — до обновления остановить producers, drain pending/running rows
  и затем republish нужную работу через application contract. Terminal beta.5
  rows остаются читаемой историей, но не являются replay source под beta.6+.
  Library не предоставляет blind fingerprint rewrite: он не доказывает
  совместимость bytes с новым graph. Если приложение обязано сохранить
  незавершённые native rows, оно должно под старой версией decode и заново
  опубликовать их с reconciliation report до переключения decoder.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
