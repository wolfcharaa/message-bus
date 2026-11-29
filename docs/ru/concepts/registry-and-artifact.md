---
doc_id: concepts.registry-and-artifact
contract_revision: 5
---

# Registry и artifact

Compiler получает ограниченный class source, валидирует declarations и создаёт детерминированный self-hashed JSON artifact.

- Production startup загружает artifact; он не сканирует filesystem и не компилирует handlers заново.

- Fingerprint меняется при изменении binding, role, method, context, message
  identity, handler middleware или скомпилированного route из `#[Delivery]`.

- Diagnostic codes `MBR001…MBR030` и внесённые в каталог
  runtime-configuration codes до `MBC013` стабильны для automation. Каждое message включает code,
  точный subject, expected state и observed state; discovery diagnostics также
  сохраняют `source_path`. Значение и исправление каждого кода приведены в
  [справочнике диагностик](../reference/diagnostics.md).

- `RegistryCompiler` преобразует method-level `#[Delivery(profile, policy)]` в
  immutable `HandlerBinding`. Artifact schema 2 сохраняет точные enum class,
  case и backed value обоих идентификаторов. Command обязан иметь один route;
  Event без route исполняется inline. Поэтому `DeliveryRoutes::fromRegistry()`
  читает только загруженный artifact, не сканирует directories и не отражает
  application attributes на production bootstrap.

- Переименование enum class/case идентификатора или изменение backed value —
  compatibility change для сохранённого artifact. Пересобирайте artifact вместе
  с application deployment; изменение worker-profile value дополнительно
  требует согласованной миграции retained durable work.

- Опциональный `ComposerDirectoryClassSource` проверяет production Composer mappings. Полный setup, build artifact и dev refresh описаны в [quick start](../getting-started/composer-directory-discovery.md).

- `RegistryRefreshPolicy::WhenStale` работает только на bootstrap, под lock и без stale fallback. `PrecompiledOnly` не принимает discovery source и не обращается к исходникам.

- Первый scanner/autoload/attribute throwable сохраняется в `RegistryCompilationResult::$primaryCause` и становится `previous` у `InvalidMessageBusConfiguration`.

- Любая hash/schema mismatch блокирует bootstrap до обработки сообщений.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
