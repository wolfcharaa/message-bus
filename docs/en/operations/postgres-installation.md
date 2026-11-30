---
doc_id: operations.postgres-installation
contract_revision: 2
---

# Installing the PostgreSQL schema

The host applies ordered SQL artifacts from `resources/migrations`; producers and workers never execute DDL at startup.

## Provision ownership once

Use a pre-provisioned deploy role as the owner of one dedicated MessageBus
schema. The runtime role needs database `CONNECT`, schema `USAGE`, and
MessageBus DML, but must not own the schema or receive `CREATE`/`ALTER`. Run the
equivalent of this bootstrap as a database administrator, substituting
host-owned names:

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

The host owns role creation, credentials, database `CONNECT`, and secret
delivery. Do not put passwords in the migration script or application image.

## Run a host-owned deploy command

Create `bin/install-message-bus-schema.php` in the host project and execute it
with the deploy role. It uses only the installed public API:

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

Run it as a serialized deploy step before producers or workers:

```bash
MESSAGE_BUS_DEPLOY_PGSQL_DSN='pgsql:host=127.0.0.1;port=5432;dbname=application' \
MESSAGE_BUS_DEPLOY_PGSQL_USER='app_message_bus_deploy' \
MESSAGE_BUS_DEPLOY_PGSQL_PASSWORD="$MESSAGE_BUS_DEPLOY_SECRET" \
MESSAGE_BUS_PGSQL_SCHEMA='message_bus' \
php bin/install-message-bus-schema.php
```

Success exits with code `0` and prints `status: valid` plus a SHA-256
`installation_fingerprint`. `migrate()` is transactional and idempotent for an
unchanged packaged manifest; a checksum, order, fingerprint, catalog, or owner
mismatch fails closed instead of repairing drift.

If the tables predate the default-privilege rule, run these grants once as the
deploy role after migration:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE
    ON ALL TABLES IN SCHEMA message_bus TO app_message_bus_runtime;
GRANT USAGE, SELECT, UPDATE
    ON ALL SEQUENCES IN SCHEMA message_bus TO app_message_bus_runtime;
```

## Validate with the runtime role

At release preflight, construct the same `PostgresSchemaManager` with the
runtime PDO and call `validate()` followed by `validateCatalog()`, or register
the manager through `Console::registerSchema()` and require
`schema:validate --format=json` to exit `0` with `valid: true`. This proves the
exact manifest/catalog and the runtime role's minimum DML grants. Producers and
workers may validate, but they never call `migrate()`.

- The manifest records component, immutable migration ID, checksum, and
  installation fingerprint.

- Keep the application schema, deploy role, and runtime grants in host-owned
  infrastructure/migration code. Back up and rehearse recovery according to the
  host's data policy; the package does not create roles, databases, or backups.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
