---
doc_id: guides.troubleshooting-diagnostics
contract_revision: 6
---

# Разбор и устранение диагностик

<a href="../../en/guides/troubleshooting-diagnostics.md">English version</a>

Это руководство задаёт порядок действий для всех 59 стабильных кодов MessageBus:
31 `MBR`, 12 `MBC`, 12 `MBD` и 4 `MBCLI`. `MBR028` является предупреждением,
остальные коды описывают failure. Точный контракт полей каждого кода находится
в [справочнике диагностик](../reference/diagnostics.md); здесь описаны вероятная
причина, первичный владелец исправления, безопасное действие и проверка результата.
Для сравнения неправильного и исправленного кода по каждому коду используйте
[каталог примеров](diagnostic-examples.md).

MessageBus выводит эту основную семантику непосредственно в диагностике:
`owner` называет первую границу ответственности, `cause` объясняет причину,
`remediation` — исправление, `verification` — проверку, а `retry_guidance` —
когда допустим повтор. Справочник нужен для углубления и примеров, но не
является обязательным декодером сообщения библиотеки.

## Безопасная последовательность

1. Сохраните исходное исключение и всю цепочку `previous`. Не заменяйте ошибку
   DI-контейнера, handler, codec или backend общей ошибкой приложения.
2. Запишите структурированный контекст: code, stage, symbol/target, expected,
   actual, message/delivery/attempt ID, `failure_class` и
   `related_failure_class`, если они доступны.
3. Прочитайте `owner`, `cause` и `remediation` из самой диагностики; префикс
   кода дополнительно указывает техническую границу.
4. Исправьте указанную причину. При необходимости откройте пример точного кода.
5. Повторите минимальную проверку, затем перестройте registry artifact или
   перезапустите только затронутую delivery согласно её policy.

| Префикс | Где возникает | Источник фактов | Действие |
| --- | --- | --- | --- |
| `MBR` | Discovery/компиляция реестра | `RegistryDiagnostic`: `symbol`, `source_path`, `expected`, `actual`, `cause_class`; исходная причина в `previous` | Исправить mapping/declaration/autoload, снова скомпилировать реестр. Не запускать runtime. |
| `MBC` | Проверка runtime-конфигурации | Target, route, policy, idempotency/resolver fields | Исправить composition root и повторить preflight. Не retry delivery. |
| `MBD` | Dispatch или worker attempt | Runtime event/status, IDs, классы ошибок и исходный throwable | Найти упавшую границу, проверить защищённые logs и применять retry только по `FailureCategory`/policy. |
| `MBCLI` | Operator CLI | `stage`, `subject`, `exception_type`, exit code | Исправить input/state либо перейти к защищённым backend/application logs. |

## Кто должен исправлять ошибку

Префикс и stage указывают границу, а не автоматически назначают виновного.
Например, `MBD108` возникает в библиотечном settlement-коде, но причиной могут
быть недоступная БД, неприменённая схема или неверный host adapter. Начинайте с
владельца из таблиц ниже:

| Владелец | За что отвечает |
| --- | --- |
| Разработчик приложения | Message/handler declarations, бизнес-код handler, application classifier и локальный middleware. |
| Интегратор | DI, context factories, routes, policies, profiles, idempotency и composition root. |
| Build/release | Composer mappings, registry artifact, совместимость build и retained payload/target. |
| Оператор/инфраструктура | PostgreSQL, процессы, права, leases, ресурсы ОС и запуск CLI. |
| Данные/миграция | Сохранённые payload, codec/fingerprint, durable name и target identity. |
| Maintainer библиотеки | Воспроизводимое нарушение публичного контракта при корректных входных данных; порядок эскалации приведён ниже. |

## Сначала используйте правильный канал

- Ошибка синхронного dispatch возвращается вызывающему коду без замены. Полный
  throwable является главным источником причины; `dispatch_failed` нужен для
  корреляции и автоматизации.
- Worker передаёт исходную ошибку в `RuntimeFailureSink`, а безопасный
  `FailureDiagnostic` сохраняет в runtime event и delivery status.
- CLI намеренно не выводит произвольный exception message, trace, payload или
  credentials. `MBCLI` указывает место, а подробности остаются в защищённых
  логах приложения/backend.

## Отличайте один сбой от повторного рендера host-приложением

Штатный MessageBus CLI выводит один читаемый блок ошибки. Для автоматизации
используйте `--format=json`: команда вернёт один versioned object. Если сырой
bootstrap приложения показывает одно исключение как `Fatal error`, `PHP Fatal
error` и framework console error, это не три попытки MessageBus. Один сбой
одновременно отобразили PHP `display_errors`, PHP `log_errors` и обработчик
ошибок host framework. Исправляйте первый стабильный MessageBus code один раз,
а дублирование display/log настраивайте отдельно на стороне приложения.

Диагностику реестра читайте в таком порядке: `code` называет правило,
`summary` — что произошло, `subject`/`source` — где искать, `expected` и
`actual` — в чём ошибка разработчика, `owner`/`cause` — кто начинает
исправление и почему, `fix` берётся из `remediation`, а `verify` и `retry`
содержат безопасное завершение работы.

## Полная карта устранения

### `MBR`: discovery и компиляция registry

`MBR` означает, что runtime ещё не должен запускаться. Исправляйте diagnostics
для одного symbol сверху вниз: `MBR014` часто является следствием более ранней
ошибки attribute/signature/autoload, из-за которой binding не был скомпилирован.

| Код | Первичный владелец и причина | Как устранить |
| --- | --- | --- |
| `MBR001` | Разработчик / build: указанный class не autoloadable либо его файл/autoloader выбросил исключение. | Откройте `source_path`, `cause_class` и `getPrevious()`. Исправьте namespace, syntax, dependency или Composer mapping; выполните `composer dump-autoload --optimize --strict-psr`, затем пересоберите registry. |
| `MBR002` | Разработчик: на методе не один `#[Handler]`, либо метод не `public`, либо `static`. | Оставьте один атрибут на одном `public` non-static методе из `symbol`. |
| `MBR003` | Разработчик: handler имеет не один и не два параметра. | Оставьте обязательный message и, при необходимости, обязательный `MessageContext`. |
| `MBR004` | Разработчик / build: первый параметр не является одним loadable concrete message type. | Замените built-in/union/intersection/unknown type на Composer-loadable класс, реализующий ровно одну роль MessageBus. |
| `MBR005` | Разработчик: второй параметр не является одним loadable subtype `MessageContext`. | Укажите exact application interface/class контекста либо удалите второй параметр. |
| `MBR006` | Интегратор: для точного context class не зарегистрирована factory. | Зарегистрируйте factory именно для класса из `symbol`; factory родителя или соседнего контекста не подходит. |
| `MBR007` | Разработчик: Command/Event handler не объявляет `: void`. | Добавьте явный `void`; результат durable handler не является dispatch-result. |
| `MBR008` | Разработчик: Query/Request handler не объявляет return type. | Объявите тип результата, соответствующий `Query<TResult>` или `Request<TResult>`. |
| `MBR009` | Разработчик: Query handler возвращает `void`. | Замените `void` на фактический result type и верните значение на всех ветках. |
| `MBR010` | Разработчик: Event handler не имеет стабильного `subscriptionId`. | Задайте непустой уникальный ID в `#[Handler('subscription.id')]`; не генерируйте его во время запуска. |
| `MBR011` | Разработчик: Query/Request/Command использует Event-only `subscriptionId`. | Удалите `subscriptionId`; для Command при необходимости используйте `bindingId`. |
| `MBR012` | Разработчик: durable Command/Event имеет ноль либо несколько `#[MessageName]`. | Оставьте ровно один атрибут со стабильным wire name и пересоберите artifact. |
| `MBR013` | Разработчик: message реализует ноль либо несколько ролей `Query`, `Request`, `Command`, `Event`. | Оставьте ровно один role interface; разделите разные сценарии на разные message classes. |
| `MBR014` | Разработчик / build: у Query/Request/Command найдено не ровно одно valid binding. | Сначала исправьте более ранние `MBR` этого symbol, затем проверьте discovery roots/classmap; оставьте один handler. Не добавляйте второй handler для маскировки missing binding. |
| `MBR015` | Разработчик: несколько bindings получили один target/subscription identity. | Назначьте Event handlers уникальные `subscriptionId`; у Query/Request/Command должен остаться один binding. |
| `MBR016` | Разработчик + владелец данных: два durable class претендуют на один persisted decoder identity. | Если retained payload могут использовать name, сохраните прежнего владельца и дайте второму классу уникальный `#[MessageName]`. Для переноса ownership сначала migrate/drain payload, затем пересоберите registry. |
| `MBR017` | Разработчик: конструктор `#[Handler]` отверг `bindingId` или `subscriptionId`. | Исправьте ID по grammar `[a-z0-9][a-z0-9._:-]{2,127}`; смотрите `cause_class`/`previous` для точного argument. |
| `MBR018` | Разработчик: параметр handler optional или variadic. | Сделайте все параметры обязательными и не variadic; defaults и `...$values` не поддерживаются. |
| `MBR019` | Разработчик: message parameter — interface/abstract/non-instantiable class. | Используйте concrete DTO message class. |
| `MBR020` | Разработчик: значение `#[MessageName]` не прошло validation. | Используйте `[a-z][a-z0-9._:-]{2,127}`; не переименовывайте уже retained wire name без migration/drain. |
| `MBR021` | Build/release: в среде компиляции нет совместимого `composer/class-map-generator:^1.8`. | Установите dependency в той stage, где строится artifact. Если registry компилируется после production `--no-dev`, пакет должен быть normal dependency. |
| `MBR022` | Build/release: явно указанный `composer.json` отсутствует, недоступен или содержит invalid JSON. | Исправьте точный path, permissions и JSON; библиотека намеренно не ищет другой файл через cwd. |
| `MBR023` | Build/release: production `autoload.psr-4`/`autoload.classmap` malformed либо указывает на missing root. | Исправьте root `autoload`, создайте каталог и обновите autoloader. `autoload-dev` и `files` не заменяют production mapping. |
| `MBR024` | Build/release / разработчик: directory traversal или PHP declaration parser завершился исключением. | Проверьте читаемость scan roots и PHP-файл из `source_path`; начните с `getPrevious()`, затем повторите discovery. |
| `MBR025` | Разработчик / build: один FQCN объявлен в нескольких discovered files. | Удалите/переименуйте duplicate declaration либо исключите лишний production root; обновите autoloader. |
| `MBR026` | Разработчик / build: namespace/FQCN не соответствует точному PSR-4 path. | Переместите файл в `expected` path либо исправьте namespace/class name; затем обновите autoloader и registry. |
| `MBR027` | Разработчик / build: пути отличаются только регистром ASCII и расходятся между filesystems. | Выберите одно написание directory/file, исправьте namespaces/references и проверьте на case-sensitive окружении. |
| `MBR028` | Интегратор / build: bounded scan не нашёл eligible declarations; это warning. | Проверьте roots, namespace prefixes и excludes. При намеренно пустом registry зафиксируйте warning как ожидаемый, иначе не продолжайте release. |
| `MBR029` | Разработчик: Query/Request/Event использует Command-only `bindingId`. | Удалите `bindingId`; Event identity задаётся через `subscriptionId`. |
| `MBR030` | Разработчик / интегратор: handler-local middleware отсутствует, не autoloadable, не реализует `HandlerMiddleware` либо не зарегистрирован в DI. | Исправьте class из `actual`, реализуйте contract, зарегистрируйте service в handler scope и перестройте registry. |
| `MBR031` | Build/release: опциональный bridge Class Discovery не смог получить кандидатов registry. | Исправьте explicit source из `symbol`, изучите защищённую цепочку `previous`, затем пересоберите registry и запустите `registry:check`. |

Для классов вне Composer boundary сначала выполните:

```bash
composer dump-autoload --optimize --strict-psr
```

`ComposerDirectoryClassSource` диагностирует declarations внутри выбранных
production roots. Файл вне всех явно выбранных mappings/directories не попадает
в scan и не может получить `MBR`; исправьте boundary по руководству
[Composer directory discovery](../getting-started/composer-directory-discovery.md).

### `MBC`: runtime composition

`MBC` означает, что declarations уже найдены, но delivery plan или runtime
composition противоречат им. Это не delivery retry: сначала исправьте bootstrap
и добейтесь чистого `registry:check`/`doctor`.

| Код | Первичный владелец и причина | Как устранить |
| --- | --- | --- |
| `MBC001` | Интегратор: Query/Request получил route, который synchronous dispatch не использует. | Удалите route/`#[Delivery]` у target из `symbol`; не создавайте фиктивный worker profile. |
| `MBC002` | Интегратор: Command отсутствует в явно overridden `DeliveryRoutes`. | Добавьте точный target ID либо стройте полный map из compiled registry. |
| `MBC004` | Интегратор: route ссылается на незарегистрированный exact `DeliveryPolicyId` enum case. | Зарегистрируйте тот же enum case в `DeliveryPolicies` или исправьте route; сравните `actual` со списком available policies. |
| `MBC005` | Интегратор: idempotent policy создана без атомарного `IdempotencyRuntime`. | Подключите idempotency boundary к той же durable transaction либо осознанно выберите non-idempotent policy. |
| `MBC006` | Интегратор: `retryLostAttempts=true` при `idempotent=false`. | Включите idempotency со стабильной identity и atomic boundary либо отключите lost-attempt retry. |
| `MBC007` | Интегратор / release: identity resolver ссылается на target, которого нет в registry. | Исправьте stale target ID, удалите resolver либо верните target в discovery; проверьте build/artifact. |
| `MBC008` | Интегратор: idempotent target не имеет exact target-scoped identity resolver. | Зарегистрируйте resolver для ID из `symbol`; global/соседний resolver не считается совпадением. |
| `MBC009` | Разработчик: Command handler не имеет одного compiled `#[Delivery]`. | Добавьте `#[Delivery(profile, policy)]` на точный method и перестройте artifact. Event может оставаться inline без attribute. |
| `MBC010` | Разработчик: Command/Event handler имеет несколько `#[Delivery]`. | Оставьте один attribute у Command и не более одного у Event. |
| `MBC011` | Разработчик: Query/Request объявляет `#[Delivery]` либо загруженный synchronous binding содержит route. | Удалите attribute/route и пересоберите artifact; synchronous role не отправляется worker. |
| `MBC012` | Разработчик: arguments `#[Delivery]` не являются valid application enum cases `WorkerProfileId`/`DeliveryPolicyId`. | Исправьте handler из `expected`, используйте backed enum с непустым string value; смотрите `cause_class`/`previous`. |
| `MBC013` | Интегратор: route ссылается на незарегистрированный exact `WorkerProfileId` enum case. | Зарегистрируйте case в `WorkerProfiles` или исправьте route до запуска producer/worker. |

### `MBD`: dispatch и worker attempt

`MBD` фиксирует стадию runtime failure, но не всегда назначает виновного.
Сначала сопоставьте `failure_class`, `related_failure_class`, IDs и защищённый
`RuntimeFailureSink`. Не replay/retry delivery только потому, что код начинается
с `MBD`: решение принимает failure category и policy после устранения причины.

| Код | Первичный владелец и причина | Как устранить |
| --- | --- | --- |
| `MBD001` | Разработчик / интегратор: synchronous dispatch не вернул результат из-за нижележащего throwable. | Используйте исходное исключение как primary cause, IDs — для correlation. Исправьте handler, middleware, DI или другой underlying boundary; не заменяйте throwable общей ошибкой. |
| `MBD101` | Данные/release / разработчик: persisted payload не прошёл codec identity, fingerprint, size/depth limit либо decode validation. | Сравните stored name/version/codec/fingerprint и `PayloadLimits` с decoder текущего build. Верните совместимый decoder или migrate/drain payload; увеличивайте limit только после проверки размера и угроз ресурсам. Handler не запускался. |
| `MBD102` | Release/данные: retained target отсутствует или несовместим с compiled registry/build. | Разверните соответствующий artifact либо выполните явную migration/drain target identity. Не перенаправляйте retained delivery на похожий handler вслепую. |
| `MBD103` | Интегратор / разработчик: context factory выбросила исключение. | Проверьте exact factory, её dependencies и данные delivery; исправьте original throwable. Handler ещё не исполнялся. |
| `MBD104` | Интегратор: DI не разрешил handler либо policy/local middleware service. | По target и requested class исправьте container registration/factory/scope. Библиотека сохраняет original container exception. |
| `MBD105` | Разработчик приложения / внешний сервис: handler выбросил исключение во время бизнес-обработки. | Исправьте original handler cause; настройте classifier для transient/permanent результата и retry только согласно policy/idempotency. |
| `MBD106` | Интегратор / разработчик: identity resolver или atomic idempotency boundary завершился ошибкой. | Проверьте target-scoped resolver, стабильность identity, transaction/connection boundary и original throwable до retry. |
| `MBD107` | Разработчик приложения: failure classifier сам выбросил ошибку при классификации другой ошибки. | Исправьте classifier так, чтобы он возвращал category для ожидаемых inputs; отдельно исследуйте primary `related_failure_class`. Не теряйте исходную handler failure. |
| `MBD108` | Оператор / backend adapter: сохранение failed-delivery outcome тоже завершилось ошибкой. | Сначала восстановите DB connectivity/schema/permissions и установите фактическое backend state по delivery/attempt ID. `failure_class` относится к settlement, `related_failure_class` — к первичному сбою; не replay до проверки состояния. |
| `MBD109` | Оператор: supervisor не создал child process. | Проверьте наличие/доступность `pcntl_fork`, process/resource limits, права и worker/profile metadata; после исправления подтвердите запуск нового child. |
| `MBD110` | Оператор / concurrency configuration: recovery обнаружил, что worker больше не владеет attempt lease. | Сверьте worker identity, clocks, lease duration и backend owner. Не завершайте attempt от старого worker; настраивайте lease с учётом максимального времени работы и idempotency. |
| `MBD111` | Оператор / интегратор: durable backend не принял Command/Event. | По `CommandNotAccepted`, target/message IDs и original failure проверьте connection, schema, constraints, permissions и availability. Повторяйте dispatch только после подтверждения, что delivery не была принята. |

### `MBCLI`: operator commands

CLI намеренно не раскрывает raw exception message. `stage` говорит, какая
операция выполнялась, `subject` — над каким объектом, `exception_type` — где
продолжать поиск в защищённых logs.

| Код | Первичный владелец и причина | Как устранить |
| --- | --- | --- |
| `MBCLI001` | Оператор: option, identifier или constructed value не прошёл validation. | Откройте `--help`, исправьте grammar/value для указанного `stage`/`subject` и повторите без изменения retained state. |
| `MBCLI002` | Оператор / конкурентный процесс: команда конфликтует с текущим state или revision. | Повторно прочитайте status/revision, убедитесь, что переход ещё допустим, и только затем повторите mutation. Не обходите guard ручным UPDATE. |
| `MBCLI003` | Оператор / инфраструктура: PDO-backed операция завершилась ошибкой. | По `stage`/`subject` найдите backend log; проверьте connectivity, schema, migrations, permissions и availability. Повторяйте после восстановления backend. |
| `MBCLI004` | Интегратор, host application либо библиотека: неожиданное исключение вне input/state/PDO классификации. | Используйте `stage`, `subject`, `exception_type` и protected application log. Если минимальное воспроизведение на public API исключает host bootstrap/adapter, эскалируйте как возможный дефект библиотеки. Не retry вслепую. |

## Когда эскалировать как дефект библиотеки

Код, выброшенный внутри namespace библиотеки, сам по себе не доказывает её
вину. Эскалируйте maintainer, если одновременно выполняются условия:

1. `actual`, public source и входная декларация удовлетворяют `expected`, но
   библиотека всё равно выдаёт diagnostic;
2. ошибка повторяется на поддерживаемой версии PHP через public API или штатный
   CLI без application-specific wrapper;
3. причина не находится в host DI/PDO, retained data, Composer mapping,
   permissions, external service либо application handler/classifier;
4. минимальный пример сохраняет code, stage, subject, `exception_type`, package
   version и безопасную часть `previous`, но не содержит payload, credentials
   или private host paths.

Если одно из условий не доказано, владельцем остаётся соответствующая boundary
из таблиц. Для issue приложите вывод `composer show romanfedorskij/message-bus`,
поддерживаемую PHP version, минимальные message/handler declarations и команду
воспроизведения.

## Проверка после исправления

В application-owned bootstrap путь является примером и должен быть заменён на
реальный файл приложения:

```bash
MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus registry:check --format=json

MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus doctor --format=json

MESSAGE_BUS_BOOTSTRAP=/path/to/message-bus-bootstrap.php \
  vendor/bin/message-bus delivery:status \
  --delivery-id='delivery:example' --format=json
```

- Для `MBR` `registry:check` не должен возвращать error; осознанно принятый
  `MBR028` остаётся warning.
- Для `MBC` `doctor` должен подтвердить registry/runtime plan до запуска
  producer и worker.
- Для `MBD` сначала проверьте retained status, затем убедитесь, что новая attempt
  использует исправленный build/artifact и что policy вообще разрешает retry.
- Для `MBCLI` повторённая команда должна завершиться своим documented success
  exit code без `error` object; одного исчезновения текста в host log недостаточно.

Не копируйте secret metadata или raw payload в переносимую диагностику ради
удобства.
