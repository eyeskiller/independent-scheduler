# Independent Scheduler

A Docker-based distributed task scheduler built with **Laravel 12 / PHP 8.3**, **PostgreSQL**, **Redis**, and **Nginx**.

It demonstrates:
- a framework-independent scheduler domain (`Scheduler\Contracts`, `Scheduler\DTO`)
- a custom Redis distributed mutex (atomic `SET NX EX` + Lua owner-checked release/refresh)
- three independent Laravel app nodes running scheduler ticks at the same time
- slot-deduplication vs overlap-prevention (two different locks)
- real execution history and a live dashboard

## Architecture

### Ports & Adapters (Hexagonal)

The scheduler execution core depends on contracts and DTOs, not on Laravel's scheduler, container, or database facades:

- `src/Contracts/` – framework-independent contracts
  - `SchedulerInterface` (register/list tasks; duplicate IDs are rejected)
  - `MutexInterface` (acquire/release/refresh leases)
  - `ScheduledJobInterface` (job contract)
  - `JobResolverInterface`, `ScheduledRunStoreInterface`, `SchedulerEventStoreInterface` (runner ports)
- `src/DTO/` – immutable value objects (`ScheduledTask`, `MutexLease`, `JobExecutionContext`, `ScheduledRun`)
- `src/Services/` – application services
  - `TaskRegistry` – demo task definitions
  - `ScheduledJobRunner` – central execution orchestration + locking + observability, using only the ports
- `src/Infrastructure/Laravel/` – Laravel adapters
  - `LaravelScheduler` translates `ScheduledTask` to Laravel schedule entries
  - `LaravelRedisMutex` implements `MutexInterface` with Redis
  - `LaravelJobResolver` resolves job classes through Laravel's container
  - `SchedulerServiceProvider` wires the components
- `src/Infrastructure/Persistence/` – Laravel DB repositories implementing the run/event store ports
- `src/Jobs/Demo/` – demo jobs

Laravel-specific code lives in the infrastructure/adapter layer and app glue (`app/Console`, `app/Http`, `routes`, migrations). Jobs may use application ports and PSR logging; they do not need to depend on Laravel's container or DB facade.

### Execution flow

1. Each node runs `php artisan schedule:work` (supervised) and a heartbeat loop.
2. `LaravelScheduler` registers each `ScheduledTask` as a Laravel scheduled command (`scheduler:run-task {id} --due=...`). The command shell captures the due UTC minute before the Artisan process starts in the background.
3. When due, the command calls `ScheduledJobRunner`.
4. Runner claims the **execution slot lock** (`slot:{task}:{YYYYMMDDHHMM}` UTC). If not acquired => `skipped_slot`.
5. Runner acquires **overlap lock** (`overlap:{task}`) when configured. If not acquired => `skipped_overlap`.
6. Runner records run start, resolves and executes the job, records success/failure, releases the overlap lock in a nested `finally`, then rethrows job failures so the Artisan process exits non-zero.
7. Events/runs are persisted to PostgreSQL; dashboard reads DB + Redis lock keys.

### Two lock types

| Lock | Key | Purpose | Release |
|---|---|---|---|
| Slot deduplication | `scheduler:slot:{taskId}:{UTCMinute}` | At most one node claims a specific scheduled occurrence | **Not released**; expires automatically after `slot_ttl_seconds` |
| Overlap prevention | `scheduler:overlap:{taskId}` | Prevents concurrent execution of the same task | Released in `finally` by owner token |

They are intentionally separate: slot lock answers "who owns this minute's occurrence?"; overlap lock answers "is this task still running?".

### Contract semantics

- `SchedulerInterface::register(ScheduledTask $task): void` registers one task; duplicate IDs and invalid cron syntax are errors. `tasks(): array` returns the tasks registered by that adapter instance (`list<ScheduledTask>`).
- `MutexInterface::acquire(string $key, int $ttlSeconds): ?MutexLease` returns `null` only for contention; backend failures throw. `release(MutexLease $lease): bool` returns `false` when the lease is expired or no longer owned. `refresh(MutexLease $lease, int $ttlSeconds): ?MutexLease` returns updated lease metadata, or `null` when ownership was lost.
- `ScheduledTask::$cronExpression` uses the five-field crontab form. Each scheduler adapter validates it with its own parser, so the shared DTO does not depend on Laravel or a cron library.
- Slot deduplication is an at-most-once claim. A node that has claimed a slot keeps that key until expiry even if it later skips because the overlap lock is busy.
- Job exceptions are recorded, the overlap lock is released, and then the original exception is rethrown. Automatic retries are not implemented.

**Crash semantics:** if a node crashes after claiming a slot but before/during execution, that slot will not be re-executed until the slot TTL expires (at-most-once claim for that occurrence). The overlap lease expires as well. Long-running jobs can call `$context->heartbeat->heartbeat()` to renew their lease; the demo `SlowJob` does this between work chunks. If renewal fails, the heartbeat throws `LeaseLostException` and the runner records a failed run. Jobs must call heartbeat periodically to use this protection. A job that ignores a lost lease may continue doing work after another node acquires the expired lock; this mutex does not provide fencing tokens for downstream writes.

### Assumptions and open questions

This implementation assumes:

- Schedules use standard five-field crontab expressions and run at minute precision. Task timezones are explicit or default to UTC.
- Every node loads the same task definitions. Redis coordinates slot claims and overlap prevention; it does not provide exactly-once effects in external systems.
- A slot is claimed at most once. A crash after claiming it, or an overlap skip, does not trigger a retry or catch-up run for that slot.
- Job failures are persisted and cause the Artisan command to exit non-zero. There is no automatic retry policy.

Questions to resolve for a production deployment:

- Should failed or missed slots be retried, and how should retries be distinguished from the original scheduled occurrence?
- Do jobs that write to external systems need idempotency keys or fencing tokens to protect against work continuing after a lease expires?
- Is minute-level cron precision sufficient, or are seconds-level schedules required?
- What timeout, cancellation, and alerting policies should apply to long-running or repeatedly failing jobs?

## Docker infrastructure

Services:
- `app-1`, `app-2`, `app-3` – same Laravel app image, different `APP_NODE_ID`; each runs `php-fpm` + `schedule:work` + heartbeat loop under `supervisord`.
- `nginx` – round-robin load balancer for HTTP only (port `127.0.0.1:8081:80` by default; override with `APP_HTTP_PORT`), forwards `X-Real-IP`/`X-Forwarded-*`, adds `X-Node-ID`/`X-Upstream-Addr` response headers.
- `postgres` – persistent execution history/events/nodes.
- `redis` – distributed locks only (AOF enabled, not exposed).

No Redis/Postgres ports are published. Dashboard is exposed only through Nginx on localhost.

## Quick start

Generate the shared application key once on a fresh checkout (keep `.env` so the
key remains stable across container restarts):

```bash
printf 'APP_KEY=base64:%s\n' "$(openssl rand -base64 32 | tr -d '\n')" > .env
```

```bash
docker compose up -d --build
```

Open: http://localhost:8081 (or the port set by `APP_HTTP_PORT`)

Useful commands:

```bash
docker compose ps
docker compose logs -f
docker compose logs -f app-1 app-2 app-3
docker compose down
docker compose down -v
```

## Demo tasks

Registered in `src/Services/TaskRegistry.php`:

- `fast-job` (`* * * * *`) – sleeps 2s, succeeds.
- `slow-job` (`* * * * *`) – runs ~75s in chunks, demonstrating overlap protection and lease heartbeat renewal.
- `failing-job` (`* * * * *`) – throws controlled exception, demonstrates failure recording.

All run every minute on all nodes; Redis decides who actually executes.

## Dashboard

The dashboard (Blade + lightweight JS polling every 2s) shows:
- cluster node cards (status/heartbeat/tick/counters/current running)
- live event feed
- task overview (cron/timezone/last/next)
- searchable/filterable run history + run detail (event timeline)
- active slot and overlap locks (owner node, TTL remaining, expiry). **Tokens are never exposed**.

## Artisan commands

```bash
php artisan schedule:list
php artisan scheduler:status
php artisan scheduler:tick --task=fast-job
php artisan scheduler:demo
```

Inside Docker:

```bash
docker compose exec app-1 php artisan scheduler:status
docker compose exec app-2 php artisan scheduler:demo
```

## How to inspect locking / behavior

```bash
# recent runs
docker compose exec app-1 php artisan scheduler:demo

# DB evidence
docker compose exec postgres psql -U scheduler -d scheduler -c "select task_id,node_id,scheduled_slot,status,duration_ms from scheduler_runs order by started_at desc limit 20;"

# lock keys (inside redis container)
docker compose exec redis redis-cli keys 'scheduler:*'
docker compose exec redis redis-cli ttl 'scheduler:overlap:slow-job'
```

## Tests

### Unit tests (no external services)

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan test --testsuite=Unit
```

Covers: task ID/cron/timezone/TTL validation, Laravel cron registration and duplicate rejection, mutex acquire/release/refresh/owner safety/fail-closed, runner success/failure/contention/disabled skip, heartbeat lease renewal, configured slot TTL, and lock release when persistence fails.

### Real Redis integration test

Runs against a real Redis (fails/skips if not configured):

```bash
# with local redis
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 php artisan test --testsuite=Feature
```

Or via Docker:

```bash
docker compose up -d postgres redis
# install dev dependencies locally first with `composer install`
# use the container's phpredis extension and mount the host test dependencies/files
docker compose run --rm --no-deps \
  -v "$PWD/vendor:/var/www/html/vendor:ro" \
  -v "$PWD/tests:/var/www/html/tests:ro" \
  app-1 php vendor/bin/phpunit --testsuite Feature --filter RedisMutexIntegrationTest
```

The integration test (`tests/Feature/RedisMutexIntegrationTest.php`) applies shared mutex adapter contract tests to Redis and starts two independent PHP processes behind a Redis barrier to race for the same key. It verifies exclusive acquisition, release/reacquire, refresh, expiry, and that an expired owner cannot release a newer lease.

The production app image installs Composer dependencies with `--no-dev` and excludes `tests/`, so it cannot run PHPUnit directly; the Docker command above supplies the host's development dependencies and tests.

The scheduler and mutex adapter contracts are reusable under `tests/Support/Contracts`; add a concrete test subclass when introducing another adapter.

### Distributed Docker verification (manual, reproducible)

```bash
docker compose up -d --build
# wait ~2 minutes for a few scheduler ticks
docker compose ps
curl -s http://localhost:8081/health
# confirm 3 nodes have heartbeats
docker compose exec postgres psql -U scheduler -d scheduler -c "select node_id,last_heartbeat_at,last_scheduler_tick_at from scheduler_nodes order by node_id;"
# confirm slot dedupe: for a given slot there is at most one non-skipped_slot execution per task
docker compose exec postgres psql -U scheduler -d scheduler -c "select task_id,scheduled_slot,count(*) filter (where status not like 'skipped_slot%') as executed, array_agg(node_id || ':' || status) from scheduler_runs group by task_id,scheduled_slot order by scheduled_slot desc, task_id limit 30;"
# confirm slow-job overlap protection (should see skipped_overlap while running)
docker compose exec postgres psql -U scheduler -d scheduler -c "select task_id,node_id,status,started_at,finished_at,duration_ms from scheduler_runs where task_id='slow-job' order by started_at desc limit 20;"
# confirm failing-job records failure but scheduler continues
docker compose exec postgres psql -U scheduler -d scheduler -c "select task_id,node_id,status,error_class,error_message from scheduler_runs where task_id='failing-job' order by started_at desc limit 10;"
```

## Adding a new scheduled job

1. Create a class in `src/Jobs/` implementing `Scheduler\Contracts\ScheduledJobInterface`.
2. Inject dependencies via constructor (resolved by Laravel container).
3. Register it in `src/Services/TaskRegistry.php` as a `ScheduledTask` (stable ID, cron, timezone, lock settings).
4. Add tests.

No controller/domain contract changes required.

## Future Crunz adapter

Because scheduling and execution use `SchedulerInterface`, `ScheduledTask`, `ScheduledJobInterface`, and runner ports:

- implement `CrunzScheduler implements SchedulerInterface`
- `register()` translates `ScheduledTask` into a Crunz task definition (cron expression, timezone, and a trigger for the task)
- wire it in a `CrunzServiceProvider` instead of `LaravelScheduler`
- keep the same runner, mutex, job resolver, and run/event store bindings if Crunz runs inside this Laravel application; a non-Laravel host must provide its own resolver and persistence adapters

The key constraint is preserved: Crunz (or Laravel) is only an adapter that triggers execution; locking and run recording live behind framework-independent services and ports.

## Known limitations / trade-offs

- **At-most-once slot claim, not exactly-once execution.** If a node crashes after claiming a slot, the slot lock prevents duplicate claim until TTL expiry but the job may not have completed.
- **TTL is not infinite protection.** Jobs that can outlive `mutexTtlSeconds` must call the context heartbeat periodically. A job that does not cooperate may outlive its lease, and this lock does not fence writes by an expired owner.
- **Slot lock retention is configurable.** `slot_ttl_seconds` controls how long a claimed slot remains in Redis; it should cover scheduler startup jitter and any retry window. It does not affect a later minute because the minute is part of the key.
- **`schedule:work` before/after hooks** emit tick markers per evaluated event; this is simple but can be noisy. A production design would emit one tick marker per scheduler loop.
- **Dashboard lock scan** uses `SCAN`/`KEYS` on a small demo keyspace; fine for a demo, not for huge keyspaces.
- **No auth on dashboard** (local demo only). Nginx/ports are bound to localhost.
- **SQLite/local artisan**: local PHP on host may be 8.2 while Docker uses 8.3; the app targets PHP 8.3 in containers.
- **Migrations run by app-1 only** (simple leader guard) to avoid startup races.

## Security notes

- Redis/Postgres not exposed publicly.
- Ownership tokens never shown in UI/API.
- Error messages are truncated and basic secret patterns redacted before persistence.
- Lock operations fail closed on Redis errors.
