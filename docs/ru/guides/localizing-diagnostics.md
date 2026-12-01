---
doc_id: guides.diagnostic-localization
contract_revision: 1
---

# Локализация заголовков диагностик

<a href="../../en/guides/localizing-diagnostics.md">English version</a>

MessageBus сохраняет коды диагностик и машинные поля независимыми от локали.
Пакет поставляет необязательные английские и русские переводы безопасного
заголовка `cause` для каждого кода `MBR`, `MBC`, `MBD` и `MBCLI`. Перевод
выполняется на presentation boundary host-приложения; dispatch, workers,
сохраняемый failure JSON, fingerprints, runtime events и сообщения исключений
сохраняют канонический контракт.

Каталоги находятся в устанавливаемом пакете:

```text
resources/translations/message_bus.en.php
resources/translations/message_bus.ru.php
```

Translation domain задаётся константой
`DiagnosticMessage::TRANSLATION_DOMAIN` (`message_bus`), а message ID совпадает
со стабильным кодом диагностики. При отсутствии перевода используется
безопасный канонический английский fallback, а не произвольное сообщение
вложенного исключения.

## Перевод на presentation boundary

Встроенные registry- и runtime-диагностики предоставляют типизированный
`DiagnosticAdvice`. Создайте отложенное сообщение и передайте его translator
host-приложения:

```php
use Symfony\Contracts\Translation\TranslatorInterface;
use Wolfcharaa\MessageBus\Diagnostics\DiagnosticMessage;

function localizedDiagnostic(
    string $code,
    \Wolfcharaa\MessageBus\Diagnostics\DiagnosticAdvice $advice,
    TranslatorInterface $translator,
    string $locale,
): string {
    $message = $advice->translation($code);
    $translated = $translator->trans(
        $message->id,
        domain: DiagnosticMessage::TRANSLATION_DOMAIN,
        locale: $locale,
    );

    return $translated === $message->id ? $message->fallback : $translated;
}

$text = localizedDiagnostic(
    $diagnostic->code,
    $diagnostic->advice,
    $translator,
    $locale,
);
```

У `RegistryDiagnostic::$advice` значение nullable для custom-кодов приложения;
при `null` используйте собственный message contract этой диагностики.
`FailureDiagnostic` всегда содержит встроенный advice. CLI JSON предоставляет
тот же стабильный код, поэтому host wrapper может переводить его тем же domain
и каталогами.

Не ветвите логику по `$text`, не разбирайте его, не сохраняйте как compatibility
identity и не заменяйте им `getPrevious()` или `RuntimeFailureSink`. Автоматизация
использует code и structured fields; локализованный текст предназначен людям.

## Symfony Translation

Translation component остаётся необязательной dependency host-приложения:

```bash
composer require symfony/translation
```

Добавьте каталог пакета в translator paths приложения:

```yaml
# config/packages/translation.yaml
framework:
  translator:
    paths:
      - '%kernel.project_dir%/vendor/romanfedorskij/message-bus/resources/translations'
```

PHP-файлы соблюдают Symfony convention `domain.locale.loader`. Приложение
по-прежнему отвечает за выбор locale, fallback locale, обновление cache и место
вывода перевода: CLI, HTTP или другой UI.

## Spiral Framework

Translator Spiral совместим с Symfony. Зарегистрируйте каталог пакета в
application bootloader; MessageBus и worker не должны выбирать global locale:

```php
use Composer\InstalledVersions;
use Spiral\Boot\Bootloader\Bootloader;
use Spiral\Bootloader\I18nBootloader;

final class MessageBusI18nBootloader extends Bootloader
{
    public function init(I18nBootloader $i18n): void
    {
        $packageRoot = InstalledVersions::getInstallPath(
            'romanfedorskij/message-bus',
        );
        if (!is_string($packageRoot)) {
            throw new RuntimeException('The installed MessageBus path is unavailable.');
        }

        $i18n->addDirectory($packageRoot . '/resources/translations');
    }
}
```

Зарегистрируйте этот bootloader приложения до рендера диагностик. В
long-lived worker передавайте locale явно, если process обслуживает больше одной
локали; не сохраняйте locale запроса в изменяемом process-global state.

## Добавление или переопределение locale

Host может предоставить собственный каталог `message_bus.<locale>.php` с теми
же ключами code и domain. Ресурсы приложения должны иметь приоритет над vendor
directory. Сохраняйте значения непустыми, а коды — без изменений. Ошибки
программирования, например неверные аргументы constructors, остаются
каноническими английскими developer exceptions и не являются контрактом
локализации end-user UI.

Проверьте каталоги пакета и паритет двуязычной документации:

```bash
composer test -- --filter DiagnosticLocalizationTest
composer docs:check
```

Условия исправления и retry описаны в
[справочнике диагностик](../reference/diagnostics.md); перевод меняет только
безопасный заголовок, но не recovery contract.
