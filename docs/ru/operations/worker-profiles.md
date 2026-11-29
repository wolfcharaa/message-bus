---
doc_id: operations.worker-profiles
contract_revision: 2
---

# Worker profiles

Один immutable profile является единственной публичной идентичностью durable
очереди и её worker pool. Приложение объявляет закрытый набор string-backed
enum вместо повторения строк profile и lane:

```php
enum AppWorkerProfile: string implements WorkerProfileId
{
    case Default = 'default';
    case Email = 'email';
}

$profiles = new WorkerProfiles([
    new WorkerProfile(AppWorkerProfile::Default),
    new WorkerProfile(AppWorkerProfile::Email, parallelism: 4),
]);

$supervisor->run($profiles->get(AppWorkerProfile::Email));
```

Все процессы, запущенные с `AppWorkerProfile::Email`, конкурируют за одну
логическую очередь. Для масштабирования этого пула запускайте больше процессов
либо увеличивайте `parallelism`; для изоляции объявляйте другой enum case.
Произвольные handler filters не являются routing contract.

- `RuntimeConfigurationRule`/`PostgresRuntime::create()` отклоняют durable route,
  чей exact enum case отсутствует в `WorkerProfiles` (`MBC013`). Это доказывает
  configured topology, но не живость OS process; для неё нужны worker
  heartbeat/status и backlog monitoring.

- Backed values должны быть непустыми и уникальными во всей topology. Это
  durable queue discriminator, поэтому изменение value требует согласованной
  миграции retained work и пересборки registry.

- Heartbeat interval должен быть заметно меньше lease и укладываться в storage outage budget.

- Child runtime factory создаёт fresh process-local connections после fork.

- External Docker/systemd grace должен превышать internal drain/kill window.

Точные signatures перечислены в [публичном API](../reference/public-api.md); при конфликте source manifest является нормативным.
