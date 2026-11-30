---
doc_id: operations.postgres-installation
contract_revision: 2
---

# Установка PostgreSQL schema

Host применяет ordered SQL artifacts из `resources/migrations`; producer и
worker никогда не выполняют DDL на startup.

## Один раз настройте ownership

Используйте заранее созданную deploy role как owner отдельной MessageBus schema.
Runtime role нужны database `CONNECT`, schema `USAGE` и MessageBus DML, но она
не должна владеть schema или получать `CREATE`/`ALTER`. Выполните эквивалентный
bootstrap от имени database administrator, подставив имена host-проекта:

```sql
CREATE SCHEMA IF NOT EXISTS message_bus
    AUTHORIZATION app_message_bus_deploy;
REVOKE CREATE ON SCHEMA message_bus FROM PUBLIC;
GRANT USAGE ON SCHEMA message_bus TO app_message_bus_runtime;

ALTER DEFAULT PRIVILEGES FOR ROLE app_message_bus_deploy IN SCHEMA message_bus
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_message_bus_runtime;
ALTER DEFAULT PRIVILEGES FOR ROLE app_message_bus_deploy IN SCHEMA message_bus
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO app_message_bus_runtime;
```

Создание ролей, credentials, database `CONNECT` и доставка secrets принадлежат
host-проекту. Не помещайте passwords в migration script или application image.

## Выполните host-owned deploy command

Создайте в host-проекте `bin/install-message-bus-schema.php` и запускайте его с
deploy role. Скрипт использует только установленный public API:

```php
<?php

declare(strict_types=1);

use Wolfcharaa\MessageBus\Adapter\Postgres\PostgresSchemaManager;

require dirname(__DIR__) . '/vendor/autoload.php';

$required = static function (string $name): string {
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException($name . ' is required.');
    }

    return $value;
};

$schema = getenv('MESSAGE_BUS_PGSQL_SCHEMA') ?: 'message_bus';
$pdo = new PDO(
    $required('MESSAGE_BUS_DEPLOY_PGSQL_DSN'),
    $required('MESSAGE_BUS_DEPLOY_PGSQL_USER'),
    $required('MESSAGE_BUS_DEPLOY_PGSQL_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$manager = new PostgresSchemaManager($pdo, $schema);
$manager->migrate();
$manager->validate();
$manager->validateCatalog();

echo json_encode([
    'schema' => $schema,
    'status' => 'valid',
    'installation_fingerprint' => $manager->installationFingerprint(),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
```

Запускайте его как сериализованный deploy step до producer и worker:

```bash
MESSAGE_BUS_DEPLOY_PGSQL_DSN='pgsql:host=127.0.0.1;port=5432;dbname=application' \
MESSAGE_BUS_DEPLOY_PGSQL_USER='app_message_bus_deploy' \
MESSAGE_BUS_DEPLOY_PGSQL_PASSWORD="$MESSAGE_BUS_DEPLOY_SECRET" \
MESSAGE_BUS_PGSQL_SCHEMA='message_bus' \
php bin/install-message-bus-schema.php
```

Успех завершается с кодом `0` и выводит `status: valid` вместе с SHA-256
`installation_fingerprint`. `migrate()` транзакционен и идемпотентен для
неизменённого packaged manifest; checksum, order, fingerprint, catalog или
owner mismatch приводит к fail-closed ошибке, а не автоматическому repair.

Если tables появились до default-privilege rule, один раз выполните эти grants
от имени deploy role после migration:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE
    ON ALL TABLES IN SCHEMA message_bus TO app_message_bus_runtime;
GRANT USAGE, SELECT, UPDATE
    ON ALL SEQUENCES IN SCHEMA message_bus TO app_message_bus_runtime;
```

## Проверьте через runtime role

Во время release preflight создайте тот же `PostgresSchemaManager` с runtime
PDO и вызовите `validate()`, затем `validateCatalog()`, либо зарегистрируйте
manager через `Console::registerSchema()` и потребуйте от
`schema:validate --format=json` код выхода `0` и `valid: true`. Это проверяет
точный manifest/catalog и минимальные DML grants runtime role. Producer и
worker могут выполнять validation, но никогда не вызывают `migrate()`.

- Manifest хранит component, immutable migration ID, checksum и installation
  fingerprint.

- Храните application schema, deploy role и runtime grants в host-owned
  infrastructure/migration code. Backup и recovery rehearsal определяются
  data policy host-проекта; пакет не создаёт роли, databases или backups.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
