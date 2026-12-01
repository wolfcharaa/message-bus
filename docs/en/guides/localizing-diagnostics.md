---
doc_id: guides.diagnostic-localization
contract_revision: 1
---

# Localizing diagnostic headlines

<a href="../../ru/guides/localizing-diagnostics.md">Русская версия</a>

MessageBus keeps diagnostic codes and machine fields locale-neutral. The
package ships optional English and Russian translations for the safe `cause`
headline of every `MBR`, `MBC`, `MBD`, and `MBCLI` code. Translation happens at
the host presentation boundary; dispatch, workers, persisted failure JSON,
fingerprints, runtime events, and exception messages retain their canonical
contract.

The catalogs are distributed at:

```text
resources/translations/message_bus.en.php
resources/translations/message_bus.ru.php
```

The translation domain is `DiagnosticMessage::TRANSLATION_DOMAIN`
(`message_bus`), and the message ID is the stable diagnostic code. A missing
translation falls back to safe canonical English rather than an arbitrary
nested exception message.

## Translate at the presentation boundary

Built-in registry and runtime diagnostics expose typed `DiagnosticAdvice`.
Create a deferred message from the advice and pass it to the host translator:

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

`RegistryDiagnostic::$advice` is nullable for application-owned custom codes;
use that diagnostic's own message contract when it is `null`. A
`FailureDiagnostic` always has built-in advice. CLI JSON exposes the same stable
code, so a host wrapper may translate it with the same domain and catalogs.

Do not branch on `$text`, parse it, persist it as a compatibility identity, or
replace `getPrevious()`/`RuntimeFailureSink` with it. Branch on the code and
structured fields; use localized text only for people.

## Symfony Translation

The translation component is an optional host dependency:

```bash
composer require symfony/translation
```

Add the packaged directory to the application's translator paths:

```yaml
# config/packages/translation.yaml
framework:
  translator:
    paths:
      - '%kernel.project_dir%/vendor/romanfedorskij/message-bus/resources/translations'
```

The PHP files follow Symfony's `domain.locale.loader` naming convention. The
application still owns locale selection, fallback locale, cache refresh, and
whether translated text is shown in CLI, HTTP, or another UI.

## Spiral Framework

Spiral's translator is Symfony-compatible. Register the packaged directory in
an application bootloader; do not make MessageBus or a worker select a global
locale:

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

Register this application-owned bootloader before rendering diagnostics. Pass
an explicit locale when long-lived workers can serve more than one locale; do
not retain request locale as mutable process-global state.

## Add or override a locale

The host may provide another `message_bus.<locale>.php` catalog using the same
code keys and domain. Application resources should take precedence over the
vendor directory. Keep every value non-empty and preserve codes exactly.
Programming errors such as invalid constructor arguments remain canonical
English developer exceptions and are not an end-user localization contract.

Verify the package catalogs and bilingual guide parity with:

```bash
composer test -- --filter DiagnosticLocalizationTest
composer docs:check
```

For correction and retry semantics, continue with the
[diagnostics reference](../reference/diagnostics.md); translation changes only
the safe headline, not the recovery contract.
