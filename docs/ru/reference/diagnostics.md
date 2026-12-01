---
doc_id: reference.diagnostics
contract_revision: 14
---

# Справочник диагностик

<a href="../../en/reference/diagnostics.md">English version</a>

Это полный справочник собственных кодов библиотеки `MBR`, `MBC`, `MBD` и `MBCLI`. Код стабильно обозначает конкретное нарушенное правило. Диагностика сама сообщает владельца, причину, исправление, проверку и условие повтора; JSON registry-диагностики также сохраняет самодостаточное английское поле `message`. Стабильная форма CLI error JSON остаётся прежней. Автоматизация должна сравнивать структурированные поля, а не разбирать текст.

Если нужно не только значение кода, но и последовательность безопасных действий,
начните с [руководства по разбору диагностик](../guides/troubleshooting-diagnostics.md).
Неправильный и исправленный фрагмент для каждого кода находится в
[каталоге примеров](../guides/diagnostic-examples.md).
Для безопасного человекочитаемого заголовка на русском, английском или другой
локали host-приложения используйте
[руководство по локализации](../guides/localizing-diagnostics.md). Код остаётся
translation ID и контрактом автоматизации.

## Как читать диагностику

Диагностика реестра содержит:

- `code` и `rule` — стабильный идентификатор правила;
- `severity` — `error` или `warning`;
- `message` — полное понятное человеку объяснение;
- `summary` — краткое описание того, что обнаружила библиотека;
- `owner` — первая ответственная граница из `DiagnosticOwner`, а не назначение юридической вины;
- `cause` — безопасное объяснение без payload, secrets и произвольного exception message;
- `remediation` — конкретное действие разработчика или оператора;
- `verification` — минимальная проверка после исправления;
- `retry_guidance` — правило безопасного повтора либо запрет слепого retry;
- `symbol` — класс, `Class::method`, имя сообщения, класс контекста или target с ошибкой;
- `subject_kind` — `symbol` для правил компилятора или `target` для runtime-конфигурации;
- `expected` и `actual` — нарушенный контракт и обнаруженная декларация/настройка;
- `cause_class` — класс исходного scanner/autoload/attribute исключения;
- `source_path` — точный файл declaration/configuration, если ошибка привязана к файлу.

Например, приватный статический handler в текстовом CLI-выводе выглядит так:

```text
1. ERROR [MBR002] A method marked as a handler has an invalid attribute count, visibility, or static modifier.
   subject: symbol "App\QueryHandler::handle"
   expected: exactly 1 #[Handler] attribute on a public non-static method
   actual: 1 #[Handler] attribute(s), private, static
   owner: application_developer
   cause: A handler method has the wrong attribute count, visibility, or static modifier.
   fix: Leave exactly one #[Handler] on one public non-static method.
   verify: Rebuild the registry artifact and run registry:check; this code must no longer be emitted.
   retry: Do not start producers or workers until registry verification passes.
```

`RegistryCompilationResult::requireRegistry()` оставляет текст исключения коротким: показывает первый код, объект, причину и действие, а за полным списком направляет в `registry:check`. Полный типизированный список остаётся в `InvalidMessageBusConfiguration::$diagnostics`, первый throwable — в `getPrevious()`. Поэтому library exception не поглощает DI/autoload/scanner ошибку и не повторяет все структурированные поля внутри каждого stack trace.

## Компилятор реестра (`MBR`)

| Код | Точное условие и место | Исправление |
| --- | --- | --- |
| `MBR001` | Класс из source не загружается либо autoloader/исходный файл выбросил исключение; `symbol` содержит FQCN, `source_path` — файл при discovery, `cause_class` и `previous` — исходную причину. | Исправьте Composer/DI autoload или код указанного файла; для thrown cause начните с `getPrevious()`, затем перестройте autoloader/artifact. |
| `MBR002` | Метод помечен `#[Handler]`, но атрибут не один, метод не public или является static; `symbol` равен `Class::method`, `actual` перечисляет количество, visibility и modifier. | Оставьте ровно один `#[Handler]` на одном public non-static методе. |
| `MBR003` | Handler имеет ноль или больше двух параметров; в `actual` указано точное количество. | Объявите один параметр сообщения и, только если нужен, один параметр контекста. |
| `MBR004` | Тип первого параметра отсутствует, является built-in/union/intersection, не загружается или не реализует `Message`; в `actual` указан объявленный reflection type. | Используйте один именованный, загружаемый Composer класс ровно одной роли сообщения. |
| `MBR005` | Второй параметр не является одним именованным загружаемым subtype `MessageContext`; в `actual` указан тип. | Типизируйте его exact application interface/class контекста. |
| `MBR006` | Для корректного класса контекста нет exact factory в `MessageContextFactoryResolver`; `symbol` содержит класс. | Зарегистрируйте factory именно для этого класса; родитель или соседний тип не подходит. |
| `MBR007` | Handler для Command или Event не объявляет `void` явно; `actual` содержит тип или `not declared`. | Добавьте явный `: void`. |
| `MBR008` | У handler для Query или Request отсутствует return type. | Объявите тип результата, обещанный контрактом сообщения. |
| `MBR009` | Handler для Query явно возвращает `void`. | Объявите не-`void` тип, соответствующий `Query<TResult>`. |
| `MBR010` | У Event handler `subscriptionId` равен null или пустой строке; `symbol` содержит метод. | Задайте стабильный `#[Handler('subscription.id')]`. |
| `MBR011` | Не-Event handler объявляет Event-only `subscriptionId`; `actual` содержит этот ID. | Уберите аргумент: независимые ID есть только у Event subscriptions. |
| `MBR012` | У durable Command или Event количество `#[MessageName]` отлично от одного; `actual` содержит количество. | Поместите ровно один корректный `#[MessageName('wire.name')]` на класс сообщения. |
| `MBR013` | Сообщение не реализует ни одной либо реализует несколько ролей из `Query`, `Request`, `Command`, `Event`; `actual` перечисляет их. | Реализуйте ровно один role interface. |
| `MBR014` | У Query, Request или Command нет ровно одного compiled handler; `symbol` содержит класс, `actual` — количество. | Сделайте доступным ровно один корректный handler. Сначала исправьте более ранние diagnostics handler. |
| `MBR015` | У двух bindings одного сообщения совпал ID; `actual` перечисляет дубли. | Задайте Event subscriptions уникальные ID; у остальных сообщений должен остаться один handler. |
| `MBR016` | Два durable-класса используют один `MessageName`; `symbol` содержит wire name, `actual` — оба класса и доступные discovery пути. Это ошибка контракта разработчика: два persisted-типа претендуют на одну decoder identity. | Сохраните прежнего владельца, если в хранилище могут быть payload с этим именем. Второму классу назначьте уникальный `#[MessageName]`; при переносе владельца сначала мигрируйте или дренируйте retained messages. После этого пересоберите реестр. |
| `MBR017` | Конструктор `#[Handler]` выбросил исключение, обычно из-за grammar `subscriptionId` или `bindingId`; `cause_class` сохраняет тип. | Оба ID должны соответствовать `[a-z0-9][a-z0-9._:-]{2,127}`. |
| `MBR018` | Параметр handler является optional или variadic; `actual` называет параметр и нарушение. | Сделайте все параметры обязательными и не variadic. |
| `MBR019` | Первый параметр реализует `Message`, но тип нельзя инстанцировать, например interface/abstract class; `actual` содержит тип. | Обрабатывайте конкретный класс сообщения. |
| `MBR020` | Конструктор `#[MessageName]` выбросил исключение; `symbol` содержит durable-класс, `cause_class` — тип. | Соблюдайте `[a-z][a-z0-9._:-]{2,127}`. |
| `MBR021` | `composer/class-map-generator` отсутствует либо его версия не соответствует `^1.8`; `symbol` содержит имя package. | Установите `composer/class-map-generator:^1.8` в окружение компиляции registry. Используйте `--dev` только для build-стадии, создающей artifact до production `--no-dev`; при компиляции после `--no-dev` установите package как обычную dependency. |
| `MBR022` | Явно переданный root `composer.json` отсутствует, не читается или содержит невалидный JSON; `source_path` указывает этот файл, `cause_class` сохраняет decode/read failure. | Исправьте путь, permissions или JSON; библиотека намеренно не ищет другой composer.json через cwd. |
| `MBR023` | Production `autoload.psr-4`/`autoload.classmap` отсутствует, имеет неверную форму либо ссылается на отсутствующий root; `symbol` называет mapping. | Исправьте root `autoload` и существование пути. `autoload-dev` и `files` не заменяют production mapping. |
| `MBR024` | Обход каталога либо PHP declaration parser выбросил исключение; `symbol` перечисляет scan roots, `cause_class` и `previous` сохраняют исходный тип. | Проверьте permissions/читаемость PHP files и исходное исключение через `getPrevious()`. |
| `MBR025` | Один FQCN объявлен в нескольких discovered files; `actual` перечисляет все пути. | Удалите/переименуйте duplicate declaration либо исключите лишний каталог из production mapping. |
| `MBR026` | Declaration находится под PSR-4 root, но FQCN не соответствует точному ожидаемому пути; `source_path` показывает фактический файл, `expected` — правильный. | Переместите файл или исправьте namespace/class name, затем пересоберите autoload и registry. |
| `MBR027` | Два discovered path prefixes отличаются только ASCII-регистром и по-разному работают на case-insensitive filesystem. | Оставьте одно написание регистра каталога/файла и исправьте namespaces/references. |
| `MBR028` | Scan завершён без единого eligible declaration; это `warning`, `actual` равно точному нулевому результату. | Проверьте roots, namespace prefixes и excludes; если пустой registry ожидаем, warning можно логировать без отказа. |
| `MBR029` | Handler роли Query, Request или Event объявляет предназначенный только для Command `bindingId`; `symbol` указывает точный метод handler. | Удалите `bindingId`. Используйте его только у Command handler; Event сохраняет идентичность в `subscriptionId`. |
| `MBR030` | Класс в `#[Handler(middleware: [...])]` отсутствует, не загружается или не реализует `HandlerMiddleware`; `symbol` указывает точный метод handler, а `actual` — индекс и значение элемента списка. | Исправьте class reference, реализуйте `HandlerMiddleware`, зарегистрируйте его в том же DI scope, что и handlers, затем пересоберите registry artifact. |
| `MBR031` | Опциональный адаптер Class Discovery завершился ошибкой до получения кандидатов реестра MessageBus; `actual` содержит только безопасные code и phase Class Discovery. | Исправьте explicit source, изучите защищённую цепочку `previous`, затем пересоберите и проверьте registry artifact. |

## Runtime-конфигурация (`MBC`)

Коды атрибутов `MBC009`–`MBC012` создаёт `RegistryCompiler` во время сборки
artifact. `DeliveryRoutes::fromRegistry()`, `RuntimeConfigurationRule` и
`PostgresRuntime::create()` проверяют загруженный либо overridden plan. Поля
`symbol` и `message` называют точный compiled target. Если constructor атрибута
выбросил исключение, `cause_class` и
`InvalidMessageBusConfiguration::getPrevious()` сохраняют исходный throwable.

| Код | Точное условие | Исправление |
| --- | --- | --- |
| `MBC001` | Для Query или Request задан explicit route, который synchronous dispatch не использует; `actual` называет точные enum cases profile и policy. | Удалите неиспользуемый `DeliveryRoute` для target из `symbol`. |
| `MBC002` | В явно overridden map `DeliveryRoutes` отсутствует route для Command target. | Настройте один durable route для Command target ID из `symbol` либо получите полный map из registry. |
| `MBC004` | Durable route ссылается на exact enum case `DeliveryPolicyId`, отсутствующий в `DeliveryPolicies`; `actual` перечисляет зарегистрированные policies. | Зарегистрируйте тот же enum case либо исправьте handler route. |
| `MBC005` | Idempotent policy используется без atomic boundary `IdempotencyRuntime`. | Добавьте `IdempotencyRuntime` в композицию durable runtime. |
| `MBC006` | `retryLostAttempts=true`, но `idempotent=false`. | Включите idempotency с корректной atomic boundary либо отключите retry. |
| `MBC007` | Identity resolver ссылается на target, которого нет в compiled registry. | Удалите/исправьте ID либо обеспечьте discovery нужного target. |
| `MBC008` | У idempotent target нет resolver для его точного target ID. | Зарегистрируйте target-scoped resolver для `symbol`. |
| `MBC009` | У Command handler нет `#[Delivery]` либо загруженный Command binding не содержит compiled route; `expected` указывает точный handler method. | Добавьте один `#[Delivery(profile, policy)]` на этот Command method и пересоберите registry artifact. Event может намеренно не иметь его для inline publication. |
| `MBC010` | У Command/Event handler больше одного `#[Delivery]`; `actual` содержит точное количество и method. | Оставьте ровно одно объявление на Command и не больше одного на Event, затем пересоберите artifact. |
| `MBC011` | Query/Request handler объявляет `#[Delivery]` либо загруженный synchronous binding содержит route. | Удалите attribute/route: synchronous roles не используют delivery route; затем пересоберите artifact. |
| `MBC012` | Constructor `#[Delivery]` или `DeliveryRoute` завершился ошибкой; `actual` называет exception и причину, `cause_class` содержит тип, а `previous` сохраняет исходное исключение. | Передайте application enum cases, реализующие `WorkerProfileId` и `DeliveryPolicyId`; оба должны быть backed непустыми строками. Исправьте handler из `expected`, затем пересоберите artifact. |
| `MBC013` | Durable route ссылается на exact enum case `WorkerProfileId`, отсутствующий в `WorkerProfiles`; `actual` перечисляет зарегистрированные profiles. | Зарегистрируйте тот же enum case в `WorkerProfiles` либо исправьте route до запуска producers или workers. |

## Runtime failure descriptors (`MBD`)

`FailureDiagnostic` — безопасный descriptor, который хранится в status и передаётся с runtime events. `summary` начинается со стабильного кода; отдельно доступны `stage`, `failure_class`, необязательный `related_failure_class`, `fingerprint` и typed `advice: DiagnosticAdvice`. `normalized()` добавляет `owner`, `cause`, `remediation`, `verification` и `retry_guidance`. Произвольные exception message, trace, payload и secrets исключены. Исходный throwable сохраняется в синхронной exception chain и передаётся в `RuntimeFailureSink`, когда эта граница доступна.

| Код / stage | Что сломалось | Что проверить |
| --- | --- | --- |
| `MBD001` / `dispatch` | Dispatch завершился ошибкой до возврата результата. | `failure_class`, класс/ID сообщения, correlation ID, target ID и thrown exception. |
| `MBD101` / `payload_decode` | Persisted payload не прошёл проверку codec identity, object-graph fingerprint, лимита bytes/depth либо декодирование до target resolution. | Сравните сохранённые message name/version/codec/fingerprint, размер и depth с зарегистрированным decoder и `PayloadLimits`; исходный `PayloadCodecMismatch`, `PayloadObjectGraphMismatch`, `PayloadSizeExceeded` либо `PayloadDepthExceeded` доступен через `RuntimeFailureSink`. Depth error сохраняет parser cause. Handler не вызывался. |
| `MBD102` / `target_resolution` | Persisted target отсутствует в compiled registry или несовместим. | Target ID, registry/build fingerprint, deployment compatibility, `failure_class`. |
| `MBD103` / `context_creation` | Factory контекста handler завершилась ошибкой. | Регистрацию handler/context, delivery/attempt IDs, `failure_class`. |
| `MBD104` / `handler_resolution` | DI container не смог получить compiled handler либо один из policy/local middleware services. | Target, requested class и исходное container exception; библиотека не заменяет его общей resolution error. |
| `MBD105` / `handler_execution` | Полученный handler выбросил исключение при обработке. | Target, message/delivery/attempt IDs, `failure_class`, исходное handler exception. |
| `MBD106` / `idempotency` | Упал identity resolver или atomic idempotency boundary. | Target/attempt IDs, настройки resolver/boundary, `failure_class`. |
| `MBD107` / `failure_classification` | Application classifier упал при обработке другой ошибки. | `failure_class` classifier и `related_failure_class` исходной ошибки. |
| `MBD108` / `delivery_settlement` | Сохранение failed-delivery outcome тоже завершилось ошибкой. | Settlement `failure_class`, исходный `related_failure_class`, delivery/attempt IDs. |
| `MBD109` / `worker_fork` | Supervisor не смог создать дочерний worker process. | Метаданные worker/profile и `failure_class`. |
| `MBD110` / `lease_recovery` | Recovery обнаружил, что worker больше не владеет попыткой. | Delivery/attempt IDs, lease timing, worker identity, backend state. |
| `MBD111` / `delivery_acceptance` | Durable backend не принял delivery для Command или Event. | Message/target IDs, backend `failure_class`, поля `CommandNotAccepted`. |

Persisted descriptors schema 1 сохраняют прежние поля `schema`, `code`, `stage`, `summary`, `failure_class`, `related_failure_class` и `fingerprint`: advice намеренно вычисляется по code и не записывается в retained JSON. Старые значения остаются читаемыми; decoder проверяет стабильные code и fingerprint и заменяет старый display summary текущим каноническим текстом. Нормализованный `RuntimeEvent` с известным `failure_code` дополнительно получает поля `failure_owner`, `failure_cause`, `failure_remediation`, `failure_verification` и `failure_retry_guidance`.

## Ошибки CLI (`MBCLI`)

Каждый стабильный CLI error object содержит `code`, `type`, `stage`, `message`, `exception_type` и необязательный `subject`. Не меняя frozen JSON schema, безопасный `message` теперь содержит `Owner`, `Cause`, `Fix`, `Verify` и `Retry`, но не копирует произвольный exception message. Текстовый вывод показывает те же значения отдельными строками один раз, без повторного рендера одной ошибки.

| Код / type | Значение | Следующая проверка |
| --- | --- | --- |
| `MBCLI001` / `invalid_input` | Option команды или создаваемое value не прошло validation. | Используйте `stage`, `subject` и command help для поиска допустимой grammar. |
| `MBCLI002` / `state_conflict` | Mutation конфликтует с retained state или revision. | Снова прочитайте status/revision и повторяйте только допустимую операцию. |
| `MBCLI003` / `backend_failure` | PDO-backed операция завершилась ошибкой. | Найдите запись по `stage`/`subject`, затем проверьте защищённые backend logs. |
| `MBCLI004` / `internal_failure` | Вышла неожиданная ошибка не из input/state/PDO. | Используйте `stage`, `subject`, `exception_type` и защищённые logs. |

## Composer discovery и неправильно размещённые классы

`ComposerDirectoryClassSource` сканирует все PHP declarations внутри явно
переданных production roots, поэтому неправильно размещённый класс теперь
виден как `MBR026`, а не исчезает из реестра. Он также выдаёт `MBR025` для
duplicate FQCN и `MBR027` для case collision.

Другие `RegistryClassSource` могут диагностировать только классы, которые они вернули:

1. Явно переданный, но не autoloadable класс даёт `MBR001` с точным именем.
2. Discovered handler с первым параметром, который не является loadable message class, даёт `MBR004` с `Class::method` и declared type.
3. Discovered Query, Request или Command, handler которого отсутствует в classmap, даёт `MBR014` и `actual: 0 compiled handler(s)`.
4. Если класс физически находится вне явно выбранных Composer mappings/directories, он намеренно вне границы scan и не диагностируется.

Четвёртый случай нужно ловить на границе autoload:

```bash
composer dump-autoload --optimize --strict-psr
```

Для нового проекта используйте [Composer directory discovery](../getting-started/composer-directory-discovery.md). `ComposerClassMapSource` остаётся вариантом для уже созданного classmap. После исправления autoload metadata перестройте registry artifact.

Diagnostics выдаются в детерминированном порядке классов и методов. Исправляйте раннюю ошибку signature/attribute до последующей cardinality error вроде `MBR014`: отсутствие binding может быть следствием первого отказа.

Точные signatures перечислены в [публичном API](public-api.md); при конфликте исполняемые source и compatibility catalogs нормативны.
