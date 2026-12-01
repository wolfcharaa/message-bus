# MessageBus agent navigation

This file is shipped with the Composer package and applies to this package
tree. When MessageBus is installed under `vendor/`, follow the host
application's instructions first and do not edit the vendor copy. Change the
host composition or prepare a patch in the upstream MessageBus repository.

## Start here

1. Read the host repository's `AGENTS.md` files and established build commands.
2. For integration or troubleshooting, read the bundled
   [`integrate-message-bus` skill](resources/skills/integrate-message-bus/SKILL.md)
   completely before changing application code.
3. Choose one documentation locale and stay in it:
   [English index](docs/en/README.md) or [Russian index](docs/ru/README.md).
4. Use only symbols documented in the generated
   [public API](docs/en/reference/public-api.md). Never import
   `Wolfcharaa\MessageBus\Internal`.

## Route by task

| Task | Read or run |
| --- | --- |
| Decide whether the package fits | [English README](README.en.md) or [Russian README](README.md) |
| Compose Query/Request and inline Event | [Orchestration guide](docs/en/getting-started/orchestration.md) and the [packaged example](examples/orchestration/run.php) |
| Add durable Command/Event delivery | [Durable PostgreSQL guide](docs/en/getting-started/durable-postgres.md) and the [durable example](examples/durable-postgres/run.php) |
| Discover handlers from Composer mappings | [Composer discovery guide](docs/en/getting-started/composer-directory-discovery.md) |
| Add global, policy, or handler middleware | [Handler middleware guide](docs/en/guides/handler-middleware.md) |
| Configure retry classification | [Failure classification guide](docs/en/guides/failure-classification.md) |
| Diagnose a failure | [Troubleshooting flow](docs/en/guides/troubleshooting-diagnostics.md), then the [diagnostic code reference](docs/en/reference/diagnostics.md) |
| Localize diagnostic text | [Diagnostic localization guide](docs/en/guides/localizing-diagnostics.md) |
| Validate a deployment | [Doctor preflight](docs/en/operations/doctor.md) |
| Migrate from v6 | [v6 to v7 migration guide](docs/en/migration/v6-to-v7.md) |

Equivalent Russian pages use the same path below `docs/ru/`.

## Integration boundaries

- The host owns its DI container, PDO lifecycle, credentials, business
  transactions, authorization, worker topology, deployment, and schedules.
- The package owns registry validation, message routing, durable state
  transitions, codec compatibility checks, and the standard PostgreSQL runtime
  composition.
- Preserve original container, handler, codec, and backend exceptions and their
  `previous` chain. Stable `MBR`, `MBC`, `MBD`, and `MBCLI` codes are lookup
  keys, not replacements for the original cause.
- Compile and validate a production registry artifact during the release. Pass
  the expected application build ID to both artifact loading and `doctor`.
- Configure explicit `PayloadLimits`, failure classification, retry budgets,
  and durable business idempotency before retryable external effects.
- Never rewrite a retained codec ID or object-graph fingerprint to make old
  payload bytes appear compatible.

## Consumer verification

Run commands from the host project root, using its PHP/Composer wrappers:

```bash
php vendor/romanfedorskij/message-bus/examples/orchestration/run.php
composer skills:show romanfedorskij/message-bus
php bin/console doctor --format=json
```

The skills command is applicable only when the host opted into `llm/skills`.
For durable integration, also run the host's PostgreSQL, worker-process, static
analysis, and application test gates before starting producers or workers.
