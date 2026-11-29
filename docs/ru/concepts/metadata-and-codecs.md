---
doc_id: concepts.metadata-and-codecs
contract_revision: 5
---

# Metadata и codecs

Message metadata отделена от payload: library владеет identity/causality/timestamps, application — только заранее объявленными portable fields.

- Metadata schema отклоняет неизвестные, nested и непереносимые значения.

- Durable payload хранит canonical message name, version, codec ID и exact bytes.

- Application регистрирует отдельный decoder для каждой retained version.
  `UpcastingJsonMessageCodec` применяет список в переданном порядке, но не
  содержит `from`/`to` metadata и не доказывает непрерывность цепочки.

- Persisted codec ID и compatibility fingerprint проверяются до вызова decoder.
  `php-native` требует точного schema-2 fingerprint пассивного source-derived
  graph.

- `MessageCodecs::fromRegistry($registry)` создаёт стандартные пары
  encoder/decoder `json` и `php-native` для каждого скомпилированного durable
  message. Передавайте mapping concrete property paths вторым аргументом только
  если native graph содержит interface или abstract type.

- Custom codec ID и историческая цепочка upcast остаются у application:
  реализуйте `MessageCodec::codecId()` и `compatibilityFingerprint()`, затем
  собирайте `MessageCodecs` явно. Автоматическая factory завершается до запуска
  runtime и указывает message class, wire name, version и неподдерживаемый
  codec, не выбирая скрытый fallback.

- `PayloadLimits` задаёт opt-in maximum encoded bytes для encode/decode,
  JSON depth и native `unserialize` depth. Byte limit действует до custom
  decoder; parser-specific count/depth внутри custom codec остаётся обязанностью
  application. Нулевые byte/native limits сохраняют compatibility: application
  не ограничивает bytes, а `unserialize` использует default PHP depth. Поэтому
  production limit выбирайте из наблюдаемого распределения payload. Нарушение
  depth во встроенном codec представлено типом `PayloadDepthExceeded` с
  message/version/codec/limit и сохраняет low-level parser error как причину.

Полный registration и negative verification custom codec приведены в
[руководстве codecs](../guides/codecs-and-upcasters.md).

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
