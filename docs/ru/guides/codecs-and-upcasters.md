---
doc_id: guides.codecs-and-upcasters
contract_revision: 2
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
  `PayloadObjectGraphMismatch` до вызова decoder. Worker сохраняет такую ошибку
  как terminal incompatible `MBD101`, handler не вызывается. Exception называет
  message name, сохранённую version, codec и expected/actual fingerprint, но не
  включает payload bytes.

- Для каждой retained name/version регистрируйте отдельный decoder. Например,
  `examples/support.php` регистрирует `UpcastingJsonMessageCodec` для version 1
  и декодирует `EncodedPayload` через `MessageCodecs`. Порядок upcasters задаёт
  application: library не выводит и не проверяет `from`/`to` versions. Перед
  изменением списка или удалением upcaster докажите отсутствие соответствующих
  retained records.

- Встроенный PHP-native graph — allowlist и compatibility boundary для
  доверенного внутреннего persistence, а не безопасный формат публичного
  ввода. Fingerprint schema 2 включает class metadata, declaring class,
  visibility, readonly state, nullable type, default и concrete implementations
  свойств. Классы с `Serializable`, `__serialize`, `__unserialize`, `__sleep`,
  `__wakeup` либо `__destruct` отклоняются; используйте JSON или application-owned
  custom codec.

- Native fingerprints schema 2 намеренно отличаются от beta.5. До включения
  нового decoder выполните drain либо явную миграцию retained PHP-native rows
  beta.5. Отсутствующий или legacy fingerprint отклоняется fail closed; скрытого
  compatibility fallback нет.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
