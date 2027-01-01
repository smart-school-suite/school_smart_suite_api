# Running the analytics engine

What it is: [analytics.md](analytics.md). API: [analytics-api.md](analytics-api.md).
Failures, monitoring, service levels: [analytics-reliability.md](analytics-reliability.md).

## Status

**Not verified in production.** The engine has never run against this project's production Redis, ClickHouse or Ably.

| Part | Implemented | Unit / feature tests | Tested against | Still open |
|---|---|---|---|---|
| Event contract, sanitizing | yes | yes | | |
| HTTP, job, database, error, notification, timetable recorders | yes | yes, in-memory buffer | HTTP also through PHP's built-in server | php-fpm and nginx; MySQL and MongoDB in real use |
| Redis buffer, live counters | yes | yes | A real local Redis 7.0, killed, emptied and filled up | Your Redis; failover to a replica |
| Outbox | yes | yes | SQLite, MariaDB 10.11 | Your MySQL |
| Batch worker | yes | yes | Local Redis and ClickHouse: three workers under load while a worker, ClickHouse and Redis were killed | Supervisor in the container; long running |
| ClickHouse schema, inserts, queries | yes | yes | A ClickHouse 26.8 server, with the restricted user below | TLS; replicas |
| Reports, access rules | yes | yes | The same | Real volumes |
| Ingestion API | yes | yes | The documented Python client | The Python scheduler |
| Ably publishing | yes | yes, with the broadcaster mocked | | A real Ably account; the apps |
| Docker and supervisor changes | yes | no | Shell syntax only; the image was not built | Build and start it |

The Redis and ClickHouse tests skip themselves when there is no `redis-server` binary or no
`ANALYTICS_TEST_CLICKHOUSE`.

> The engine is not connected to the application yet. Do [that](analytics.md#connecting-the-engine) first.

## Set-up

1. **Redis 6.2 or later**, not a cluster, with:

   ```
   maxmemory-policy noeviction
   appendonly yes
   appendfsync everysec
   ```

   Its own instance is best. Sharing one with a cache that needs eviction is not safe. Start with 2 GB (see
   [memory](analytics.md#redis)). Without persistence a Redis restart loses the events still waiting.

2. **ClickHouse**, a currently supported release. The tests ran on 26.8; run the
   [ClickHouse tests](#integration-checklist) against yours. As its administrator, with your own password:

   ```sql
   CREATE DATABASE sss_analytics;
   CREATE USER sss_analytics IDENTIFIED BY '<choose a password>';
   GRANT SELECT, INSERT, CREATE TABLE, CREATE VIEW, ALTER TABLE ON sss_analytics.* TO sss_analytics;
   ```

   Use TLS (`CLICKHOUSE_HTTPS=true`, usually port 8443) unless it is on a private network.

3. **Set the variables** in Infisical ([secrets.md](secrets.md)), on `staging` first: `ANALYTICS_ENABLED=true`,
   `ANALYTICS_REDIS_*`, `CLICKHOUSE_*`. Inside the container `127.0.0.1` is the container itself; servers on the host
   are `host.docker.internal`.

4. **Deploy**, and run `php artisan migrate`: it creates `analytics_outbox`. With `RUN_MIGRATIONS=true` the entrypoint installs the ClickHouse tables; otherwise run
   `php artisan analytics:clickhouse-install`. `--pretend` prints the statements.

5. **Check:**

   ```bash
   docker exec school-smart-app php artisan analytics:status
   ```

   "Waiting" should fall to 0 within seconds and "Stored" grow.

6. **Give access.** Put the ids of trusted admins in `ANALYTICS_PLATFORM_ADMIN_IDS` and
   `ANALYTICS_TENANT_ADMIN_IDS`. Give branch admins the permission `schoolAdmin.systemAnalytics.view`.

7. **Live updates**, when the rest runs well: `ABLY_KEY`, `BROADCAST_CONNECTION=ably` and `ANALYTICS_PUBLISHING_ENABLED=true`.

### Upgrading an engine that already runs

Migrate first, then replace the workers (`supervisorctl restart laravel-analytics-worker`, or deploy). Waiting events and open
batches of the old version are taken over. Live counting begins anew; until it covers a period again (25 hours), reports
use ClickHouse. Let old and new versions run side by side for minutes, not days: they name live counters differently.

**Dashboards must change** if they show the data inside Ably messages: these now only say what changed. Fetch the
`realtime` report instead, or set `ANALYTICS_PUBLISH_PAYLOAD=snapshot` until they do.

**To switch off**, set `ANALYTICS_ENABLED=false` and redeploy. Run `analytics:flush` first to store what still waits.

## Workers

| Process | Started by | Needed |
|---|---|---|
| `analytics:work` | supervisor, with `ANALYTICS_ENABLED=true` | Always: without it nothing reaches ClickHouse |
| `analytics:publish` | supervisor, with `ANALYTICS_PUBLISHING_ENABLED=true` too | For live updates. One publishes at a time, others stand by |
| `analytics:sample` | Laravel scheduler, every minute | For queue backlog and host metrics. Staging needs `ENABLE_SCHEDULER=true` |
| `analytics:health --alert`, `analytics:reconcile` | Laravel scheduler, every minute and every hour | For alerts. Staging needs `ENABLE_SCHEDULER=true` |

`analytics:work` also delivers the outbox, checks the memory of Redis and cleans up.

`analytics:work` is not a queue job: it runs all the time and must not hold up e-mails. It exits every hour and is restarted, and on `SIGTERM` finishes
its batch first. More than one may run; `--dataset=http_requests` gives a busy dataset its own.

| Command | |
|---|---|
| `analytics:status` | Buffers, dead letters, whether both stores answer |
| `analytics:flush [dataset]` | Store everything that waits, now |
| `analytics:dead-letters {dataset}` | Show refused records (`--json`: in full); `--replay`, with `--id=` only some; or `--purge` |
| `analytics:health` | All checks; exit code 0, 1 or 2 |
| `analytics:reconcile` | Compare the stores; `--repair` builds wrong hours again |
| `analytics:clickhouse-install` | Create or update tables and retention |

## Failure and recovery

| What fails | What happens | What to do |
|---|---|---|
| ClickHouse is down, overloaded, or refuses the login | Batches wait and are retried without end. Old reports are marked incomplete, recent ones still work | Restore it; the rest is automatic. Watch "Waiting" |
| ClickHouse is down so long that buffers fill | At 80% requests and metrics are no longer stored, when full, business events go to `analytics_outbox`; live counters go on | Raise `ANALYTICS_BUFFER_MAX_LENGTH` if Redis has room |
| ClickHouse refuses rows | 5 attempts, then the bad ones are found and become dead letters, logged as an error | Read the reason with `analytics:dead-letters`, fix it, then `--replay` |
| Redis is down | The app works on. Business events wait in `analytics_outbox`, requests and metrics are given up and counted as lost | Restore it |
| Redis lost its data | Live counting begins anew; ClickHouse answers for the time before. Critical events are sent again, other waiting ones are lost | Nothing |
| A worker dies | Another takes over its batch after 120 seconds, without loss | Nothing |
| Ably is down | A warning in the log; the next cycle tries again | Nothing |
| The outbox table cannot be written | Critical events take the queue, or else the normal way | Migrate |

**Alert on** what `analytics:health` reports: [watching it](analytics-reliability.md#watching-it).

## Row policies

Optional. Reports then read as a second user, and ClickHouse shows it only the school or branch the report is for, even if a
filter were ever forgotten in the code. As administrator, with your own password:

```sql
CREATE USER sss_analytics_reader IDENTIFIED BY '<choose a password>' SETTINGS readonly = 2;
GRANT SELECT ON sss_analytics.* TO sss_analytics_reader;
-- For each table but analytics_schema and analytics_losses:
CREATE ROW POLICY sss_scope ON sss_analytics.http_requests USING
  getSetting('SQL_scope') = 'platform'
  OR (getSetting('SQL_scope') = 'tenant' AND tenant_id = getSetting('SQL_scope_id'))
  OR (getSetting('SQL_scope') = 'branch' AND school_branch_id = getSetting('SQL_scope_id'))
TO sss_analytics_reader;
```

The server must allow settings beginning with `SQL_` (`<custom_settings_prefixes>SQL_</custom_settings_prefixes>`). Then set
`CLICKHOUSE_READER_USERNAME` and `CLICKHOUSE_READER_PASSWORD`. A statement that names no scope is refused.

## Environment variables

Only these need a value; everything else has a default.

| Variable | Default | |
|---|---|---|
| `ANALYTICS_ENABLED` | `false` | The main switch |
| `ANALYTICS_REDIS_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD` | the `REDIS_*` values | With its own host, the `REDIS_*` credentials are not sent there |
| `ANALYTICS_REDIS_DB` | `2` | |
| `CLICKHOUSE_HOST`, `_PORT`, `_DATABASE`, `_USERNAME`, `_PASSWORD`, `_HTTPS` | `127.0.0.1`, `8123`, `sss_analytics`, `default`, empty, `false` | |
| `ANALYTICS_PLATFORM_ADMIN_IDS`, `ANALYTICS_TENANT_ADMIN_IDS` | empty: nobody | Comma-separated ids |
| `ANALYTICS_INGEST_SCHEDULER_SECRET` | empty: refused | A long random value |
| `ANALYTICS_PUBLISHING_ENABLED` | `false` | |
| `ANALYTICS_REDIS_MEMORY_LIMIT_MB` | `0`: use the `maxmemory` of Redis | Needed where that is not set, to slow down before Redis is full |
| `CLICKHOUSE_READER_USERNAME`, `_PASSWORD` | empty: not used | [Row policies](#row-policies) |

<details><summary>Tuning</summary>

| Variable | Default | |
|---|---|---|
| `ANALYTICS_DRIVER` | `redis` | `memory` (tests) or `null` (drop everything) |
| `ANALYTICS_{HTTP,JOBS,DATABASE,NOTIFICATIONS,ERRORS,BUSINESS_EVENTS,SYSTEM_METRICS,LIVE}_ENABLED` | `true` | Switch off one part |
| `ANALYTICS_BATCH_{DATASET}` | 5000 requests, database, system; 2000 events, jobs, notifications; 1000 errors; 500 scheduler | Records in a full batch |
| `ANALYTICS_FLUSH_INTERVAL` | `5` | Seconds until a batch that is not full is sent |
| `ANALYTICS_BUFFER_MAX_LENGTH`, `ANALYTICS_BUFFER_SHED_AT` | `200000`, `0.8` | Per dataset |
| `ANALYTICS_REDIS_SHED_AT`, `_STOP_LIVE_AT` | `0.8`, `0.9` | Shares of the memory of Redis |
| `ANALYTICS_OUTBOX_ENABLED`, `_BATCH`, `_CONFIRM_AFTER` | `true`, `500`, `30` | The last in seconds, longer than the flush interval |
| `ANALYTICS_OUTBOX_RESCUE`, `_RESCUE_MAX_ROWS` | `true`, `100000` | Business events while Redis is away |
| `ANALYTICS_RETRY_WORKER_MAX_SECONDS` | `30` | Longest rest of a worker while ClickHouse is away |
| `ANALYTICS_QUERY_MAX_PENDING` | `20000` | Waiting events one report adds up |
| `ANALYTICS_HEALTH_ALERTS`, `_DELAY_WARNING`, `_DELAY_CRITICAL` | `true`, `120`, `900` | |
| `ANALYTICS_PUBLISH_PAYLOAD` | `signal` | `snapshot`: messages hold the figures |
| `ANALYTICS_LEASE_SECONDS` | `120` | Must be longer than an insert may take |
| `ANALYTICS_RETRY_MAX_ATTEMPTS`, `_BASE_SECONDS`, `_MAX_SECONDS` | `5`, `2`, `300` | |
| `ANALYTICS_DEAD_LETTER_MAX_LENGTH` | `50000` | |
| `ANALYTICS_DEDUPE_TTL` | `86400` | |
| `ANALYTICS_COLLECTOR_MAX_EVENTS` | `1000` | Per request or job |
| `ANALYTICS_REDIS_TIMEOUT`, `_READ_TIMEOUT`, `_CIRCUIT_SECONDS` | `0.5`, `5`, `15` | |
| `CLICKHOUSE_CONNECT_TIMEOUT`, `CLICKHOUSE_TIMEOUT` | `3`, `30` | |
| `ANALYTICS_CLICKHOUSE_INSERT_MAX_SECONDS`, `_QUERY_MAX_SECONDS`, `_QUERY_MAX_MEMORY` | `25`, `8`, 1 GB | |
| `ANALYTICS_LIVE_{MINUTE,FIVE_MINUTE,HOUR,DAY,BREAKDOWN}_TTL` | 3 h, 25 h, 3 d, 15 d, 26 h | Seconds |
| `ANALYTICS_LIVE_BREAKDOWN_MAX` | `1000` | Members of a breakdown |
| `ANALYTICS_ACTIVE_USER_WINDOW`, `_WINDOWS` | `15`, `5,15,60` | Minutes |
| `ANALYTICS_RETENTION_{TABLE}` | see [ClickHouse](analytics.md#clickhouse) | Days; run `analytics:clickhouse-install` after a change |
| `ANALYTICS_SLOW_QUERY_MS`, `ANALYTICS_MAX_SLOW_QUERIES` | `500`, `5` | The second per request |
| `ANALYTICS_CAPTURE_STATEMENTS`, `ANALYTICS_CAPTURE_ERROR_MESSAGES` | `true`, `false` | |
| `ANALYTICS_MONITORED_QUEUES` | `push,default` | |
| `ANALYTICS_QUEUE_CONNECTION`, `ANALYTICS_QUEUE` | the default one, `default` | For critical events without an outbox |
| `ANALYTICS_CACHE_LIVE_TTL`, `_HISTORICAL_TTL` | `5`, `300` | |
| `ANALYTICS_QUERY_RATE_PER_MINUTE`, `ANALYTICS_INGEST_RATE_PER_MINUTE` | `120`, `120` | |
| `ANALYTICS_PUBLISH_INTERVAL`, `_SCOPES`, `_MAX_SCOPES` | `10`, `platform,tenant,branch`, `200` | More scopes means more Ably messages |

</details>

## Integration checklist

On staging, with the real services. None of this has been done.

- [ ] The image builds; `supervisorctl status` shows the worker (and the publisher)
- [ ] `analytics:status` reports both stores reachable and the schema up to date
- [ ] `redis-cli config get maxmemory-policy` answers `noeviction`
- [ ] Use each app for a few minutes: `requests` shows route templates, no ids and no query strings
- [ ] Log in, publish a result, pay a tuition fee: the events appear once each, for the right branch
- [ ] Generate a timetable: `scheduler` shows the run
- [ ] A branch admin gets 403 for another branch, for the university and for the platform; a student gets 403 everywhere
- [ ] Look through `properties` in ClickHouse for personal data
- [ ] Stop ClickHouse for 10 minutes under use, start it: "Waiting" falls to 0 and the hourly counts match
- [ ] Stop Redis for a minute: the app stays usable and fast
- [ ] Kill the worker during a batch: no loss, no duplicates
- [ ] Follow a channel with a real Ably token; try another branch's channel and be refused
- [ ] Send events from the Python scheduler
- [ ] Compare one day in `requests` with the nginx access log

To run the automated ClickHouse tests against a server, use a throw-away database whose name ends in `_test`:

```bash
ANALYTICS_TEST_CLICKHOUSE=user:password@host:8123/analytics_test vendor/bin/phpunit tests/Feature/Analytics
```

## Load test checklist

Not done. These figures are from one development container with Redis and ClickHouse on the same
machine. They show that nothing is badly wrong, not what production can carry.

| Measured | Result |
|---|---|
| Before the response, on a very small request | 0.54 ms (median) in all |
| After the response, one event per request | 0.56 ms (median) |
| Buffering, four events at a time, one process | 0.50 ms per event |
| A critical event, added to its transaction (MariaDB) | 0.23 ms (median) |
| Storing 20,000 waiting events, one worker | about 37,000 per second |
| Worker memory | 59 MB |
| Raw rows of one university in 10 million, one day | 20 ms; of the whole platform 0.3 s |
| 48,000 events in 24 s while a worker, ClickHouse and Redis were killed | all stored once; slowest append 16 ms |

- [ ] Expected peak requests per second, and twice that, for 30 minutes: "Waiting" does not grow
- [ ] p95 of the API with analytics on and off, under the same load
- [ ] Redis: memory, CPU, and `slowlog get` (each script blocks Redis for its length)
- [ ] php-fpm: enough free workers, because recording happens before a worker is free again
- [ ] ClickHouse: number of active parts per table stays level; insert time
- [ ] The time to catch up after an hour without ClickHouse
- [ ] `requests` and `endpoints` over 90 days with a year of data: under 2 seconds
- [ ] Ably messages per hour, against the plan's limit
