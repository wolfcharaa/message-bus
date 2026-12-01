---
doc_id: index
contract_revision: 2
---

# Документация MessageBus

Выберите задачу, с которой начинается интеграция. Все страницы ниже относятся
к текущей release-линии пакета и ведут к публичному API либо исполняемому
примеру.

## Первый запуск

- [Оркестрация без очереди](getting-started/orchestration.md)
- [Durable PostgreSQL runtime](getting-started/durable-postgres.md)
- [Обнаружение классов через Composer](getting-started/composer-directory-discovery.md)

## Модель библиотеки

- [Сообщения и handlers](concepts/messages-and-handlers.md)
- [Delivery и attempts](concepts/delivery-and-attempts.md)
- [Registry и artifact](concepts/registry-and-artifact.md)
- [Metadata и codecs](concepts/metadata-and-codecs.md)
- [Workers и процессы](concepts/workers-and-processes.md)

## Настройка и расширение

- [Delivery policies](guides/delivery-policies.md)
- [Handler middleware](guides/handler-middleware.md)
- [Failure classification](guides/failure-classification.md)
- [Codecs и upcasters](guides/codecs-and-upcasters.md)
- [Atomic idempotency](guides/atomic-idempotency.md)
- [Custom context](guides/custom-context.md)
- [Metadata enrichment](guides/metadata-enrichment.md)
- [Runtime observer](guides/runtime-observer.md)
- [Custom delivery backend](guides/custom-delivery-backend.md)
- [Тестирование durable messages](guides/testing-durable-messages.md)
- [Диагностика и устранение ошибок](guides/troubleshooting-diagnostics.md)
- [Примеры исправления всех диагностик](guides/diagnostic-examples.md)
- [Локализация заголовков диагностик](guides/localizing-diagnostics.md)

## Эксплуатация

- [Release preflight через doctor](operations/doctor.md)
- [Установка PostgreSQL schema](operations/postgres-installation.md)
- [Worker profiles](operations/worker-profiles.md)
- [Pause и resume](operations/pause-resume.md)
- [Status, cancel и replay](operations/status-cancel-replay.md)
- [Recovery и pruning](operations/recovery-and-pruning.md)

## Миграция и справочники

- [Переход v6 → v7](migration/v6-to-v7.md)
- [Карта возможностей](reference/capability-map.md)
- [Конфигурация](reference/configuration.md)
- [CLI](reference/cli.md)
- [Диагностики](reference/diagnostics.md)
- [Delivery states](reference/delivery-states.md)
- [Runtime events](reference/runtime-events.md)
- [Database schema](reference/database-schema.md)
- [Публичный PHP API](reference/public-api.md)
