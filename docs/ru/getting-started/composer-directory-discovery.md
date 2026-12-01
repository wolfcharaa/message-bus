---
doc_id: getting-started.composer-directory-discovery
contract_revision: 3
---

# Автопоиск handlers через Composer

`ComposerDirectoryClassSource` даёт быстрый старт проекту, который не хочет
составлять список message/handler-классов вручную. Источник использует
`composer/class-map-generator` как PHP declaration parser, сканирует только
явно ограниченные корни и возвращает компилятору точный путь каждого класса.

## Установка

Dependency нужна именно в окружении, которое компилирует реестр. Для
multi-stage сборки, где artifact создаётся до production `--no-dev`, её удобно
оставить dev dependency:

```bash
composer require --dev composer/class-map-generator:^1.8
```

Если production image собирается через `composer install --no-dev`, сначала
скомпилируйте artifact на build-стадии с dev dependencies, затем перенесите
artifact в runtime image.

Если реестр компилируется уже после `composer install --no-dev`, package должен
быть обычной build/runtime dependency этого окружения:

```bash
composer require composer/class-map-generator:^1.8
```

## Вариант 1: production mappings из composer.json

Передавайте абсолютный либо известный приложению путь явно; источник не ищет
`composer.json` через текущий working directory:

```php
use Wolfcharaa\MessageBus\Registry\ComposerDirectoryClassSource;

$source = ComposerDirectoryClassSource::fromComposerJson(
    __DIR__ . '/composer.json',
);
```

Читаются только root `autoload.psr-4`, `autoload.classmap` и
`autoload.exclude-from-classmap`. `autoload-dev` и `autoload.files` не становятся
корнями discovery. Поэтому тестовые doubles и bootstrap files не попадают в
production registry случайно.

## Вариант 2: явные каталоги

```php
$source = new ComposerDirectoryClassSource(
    directories: [__DIR__ . '/src/Message', __DIR__ . '/src/Handler'],
    namespacePrefixes: ['App\\Message\\', 'App\\Handler\\'],
    excludedDirectories: [__DIR__ . '/src/Handler/Legacy'],
);
```

Здесь каталоги работают как classmap roots, а namespace prefixes ограничивают
результат. Вложенные symlink-каталоги не обходятся. Явно переданный symlink-root
разрешается через `realpath`, поэтому его граница остаётся известной.

## Вариант 3: общий source Class Discovery

Если приложение уже использует `romanfedorskij/class-discovery`, установите его
в окружение компиляции registry и адаптируйте один explicit described source
вместо поддержки application-local listener:

```bash
composer require --dev romanfedorskij/class-discovery:^1.0.0-alpha.2
```

```php
use Wolfcharaa\ClassDiscovery\ComposerJsonSource;
use Wolfcharaa\MessageBus\Bridge\ClassDiscovery\ClassDiscoveryRegistrySource;

$source = new ClassDiscoveryRegistrySource(
    new ComposerJsonSource(__DIR__ . '/composer.json'),
);
```

Адаптер выбирает классы, реализующие `Message`, и классы с effective-методами
`#[Handler]`. Класс, совпавший по обоим условиям, возвращается один раз. Метод
`resources()` вызывает только `DescribedDiscoverySource::describe()`: он не
каталогизирует, не загружает и не рефлексирует application classes. Полный
discovery запускается только тогда, когда artifact policy MessageBus запросила
пересборку.

MessageBus по-прежнему владеет compiled registry, валидацией, lock и атомарной
публикацией artifact. Class Discovery не владеет ни этим artifact, ни решением
о freshness. Ошибка Class Discovery становится `MBR031`, а исходный
`DiscoveryFailed` и его защищённая причина остаются в цепочке `previous`.

## Build и production startup

```php
use Wolfcharaa\MessageBus\Registry\RegistryArtifact;
use Wolfcharaa\MessageBus\Registry\RegistryArtifactLoader;
use Wolfcharaa\MessageBus\Registry\RegistryArtifactStore;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;

$artifactPath = __DIR__ . '/var/cache/message-bus-registry.json';
$buildId = $_SERVER['APP_BUILD_ID'] ?? null;

// Build stage: class-map-generator установлен.
$registry = (new RegistryCompiler())->compile($source)->requireRegistry();
(new RegistryArtifactStore())->write(
    RegistryArtifact::fromRegistry($registry, $buildId),
    $artifactPath,
);

// Production bootstrap: filesystem discovery не выполняется.
$registry = (new RegistryArtifactLoader())->load(
    $artifactPath,
    applicationBuildId: $buildId,
);
```

`requireRegistry()` сохраняет исходный scanner/autoload/attribute throwable в
`InvalidMessageBusConfiguration::getPrevious()`. Полный типизированный список
остаётся в `$exception->diagnostics`; library error не заменяет ошибку DI или
autoloader общей формулировкой.

## Автопересборка только для dev

```php
use Wolfcharaa\MessageBus\Registry\RegistryArtifactLoader;
use Wolfcharaa\MessageBus\Registry\RegistryRefreshPolicy;

$isDev = ($_SERVER['APP_ENV'] ?? 'prod') === 'dev';
$registry = (new RegistryArtifactLoader())->load(
    artifactPath: $artifactPath,
    policy: $isDev
        ? RegistryRefreshPolicy::WhenStale
        : RegistryRefreshPolicy::PrecompiledOnly,
    source: $isDev ? $source : null,
    applicationBuildId: $buildId,
);
```

`WhenStale` на bootstrap хеширует configuration и PHP resources. При изменении
он берёт межпроцессный lock, повторно проверяет freshness, компилирует и атомарно
заменяет artifact и `.meta.json`. Ошибка пересборки прерывает bootstrap: старый
artifact молча не возвращается. Проверки не выполняются на каждом `dispatch()`.
Долгоживущий worker нужно перезапустить обычным механизмом приложения.

`PrecompiledOnly` не принимает source — это проверяемая гарантия отсутствия
production scan. Каталог artifact должен существовать и быть writable только
для build/dev refresh; production loader требует чтение готового файла.

`WhenStale` всё равно читает и хеширует описанные PHP resources на каждом
bootstrap. В request-per-process dev окружении большого проекта при измеримой
цене этой проверки лучше использовать явную compile/watch-команду, а HTTP
запускать через `PrecompiledOnly`. Решение остаётся за host: автоматический
refresh удобнее, явная пересборка даёт минимальную задержку запроса. Stage и
production всегда должны получать собранный artifact и использовать
`PrecompiledOnly`.

## Что проверяется

- duplicate declarations и пути, различающиеся только регистром;
- точное соответствие production PSR-4 пути и namespace;
- отсутствующий/невалидный composer.json и mappings;
- ошибки scanner/parser с сохранением исходного throwable;
- пустой scan как warning;
- все message и handler declarations. Scanner видит несколько классов в одном
  файле для точной диагностики, но strict PSR-4 отклоняет лишние declarations
  через `MBR026`; это не поддерживаемая production-структура.

Коды `MBR021`–`MBR028`, поля и исправления приведены в
[справочнике диагностик](../reference/diagnostics.md). Запускаемый минимальный
пример находится в `examples/composer-discovery/run.php`.
