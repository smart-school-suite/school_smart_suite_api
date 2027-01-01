# Reliability of the analytics engine

What it guarantees, what happens when something breaks, how to watch it, and what it needs from
the infrastructure. What it is: [analytics.md](analytics.md). Running it: [analytics-operations.md](analytics-operations.md).

## Guarantees

| | Guaranteed | Not guaranteed |
|---|---|---|
| **Important events** (`Analytics::critical()`) | Saved in the same database transaction as the business change. The row stays until ClickHouse has the event, so losing Redis, its disk, or a worker does not lose it | Survival of the loss of the main database itself |
| **Other business events, errors, jobs, notifications** | Once in Redis, they stay until ClickHouse confirms them. While Redis is away or full they go to the same table (at most `ANALYTICS_OUTBOX_RESCUE_MAX_ROWS`) | Events of up to a second before a Redis crash (`appendfsync everysec`); events of a PHP process killed before it has sent them |
| **Requests, database and system metrics** | The same while Redis is up and has room | They are given up first when Redis is away or nearly full. Each loss is counted |
| **Delivery** | At least once | Exactly once. Repeats are recognised by event id, see below |
| **Reports** | Never present missing data as zero or complete: `meta.complete` is `false`, with the reasons | |
| **The app** | Analytics never fail a request. The one exception: a deadlock or lost connection while writing an important event inside a transaction is passed on, because that transaction is gone | |

**Repeats** are stopped in four places: the id in Redis (a day); before every insert the worker asks ClickHouse which
events it has; a batch sent twice has the same token, which ClickHouse ignores, also in the hourly aggregates; raw tables
are read with `FINAL`. One way to count twice is left: an insert whose answer was lost is still
running when the next worker asks, *and* Redis forgot the batch. `analytics:reconcile` finds and repairs that.

**Losses are written down.** Everything given up is counted per hour, dataset and reason: first in a file on the
server, then in Redis, then in the ClickHouse table `analytics_losses`. Reports of that hour say so.

| Reason | |
|---|---|
| `shed` | Left out on purpose because the buffer or Redis was nearly full. Still counted live |
| `redis_unavailable` | Redis was away, and the event was of a kind that is not rescued, or the table was full |
| `too_many_at_once` | One request made more than `ANALYTICS_COLLECTOR_MAX_EVENTS` |
| `missing_from_buffer` | A record of an open batch was no longer in Redis |
| `dead_letters_full` | The oldest dead letter made room for a new one |
| `redis_restarted` | Redis restarted or was replaced. How many events that cost is unknown: recorded as 0, reported as `possible_gap` |

## Failure model

"Tested" names the test in `tests/Feature/Analytics`: **F** = `FailureTest`, **R** = `FailureReportTest` (real ClickHouse).

| What fails | What happens | Recovery | Tested |
|---|---|---|---|
| Redis down while collecting | One short timeout, then nobody waits. Business events go to the outbox table | Automatic within `ANALYTICS_REDIS_CIRCUIT_SECONDS` | F |
| Redis restarts with waiting events | They are read from the append-only file; open batches go on | Automatic | F |
| Redis loses everything | Important events are sent again from the outbox. Live counting begins anew; reports use ClickHouse | Automatic | F |
| A live counter is missing or damaged | Noticed, because every counter is listed. Counting begins anew, reports add up ClickHouse and waiting events | Automatic, at the next read | R |
| Redis fills up | At 80% requests and metrics are shed, at 90% live counting stops. The worker can still empty a full Redis | Automatic | F |
| ClickHouse down | Batches wait without limit on attempts. Recent figures go on, older ones are `null` | Automatic | F, R |
| Insert times out but succeeded | The retry is recognised | Automatic | F |
| Worker dies before, during or after an insert | Another takes the batch over after `ANALYTICS_LEASE_SECONDS` | Automatic | F, R |
| Two workers hold the same batch | The first can no longer confirm, extend or release it | | F |
| Redis fails over to a replica that had not heard of an insert | The worker asks ClickHouse first and stores only what is missing | Automatic | F |
| A bad record | The batch is halved until it is found. It alone becomes a dead letter, with its reason, attempts and errors | Fix the cause, then `--replay` | F |
| Events late or out of order | Counted in the hour in which they happened | | R |
| Ably down, messages missed | Collecting, storing and reports go on. A dashboard asks the API | Automatic | R |
| The main database down | Reports of signed-in users fail with the sign-in. Collecting goes on through Redis | Automatic | R (partly) |

## Recovery objectives

Estimates from the design and its defaults, to be checked on staging.

| Event of | Data lost (RPO) | Until figures are right again (RTO) |
|---|---|---|
| Worker death | none | 2 minutes (lease) |
| ClickHouse outage of *t* | none, until a buffer is full: 200,000 per dataset | the backlog at some 30,000 events/s per worker |
| Redis restart with append-only file | important events: none. Others: up to 1 second | seconds |
| Redis and its disk lost | important events: none. Others: those waiting, normally 5 seconds' worth | seconds; live counters are complete again after 25 hours, reports before |
| ClickHouse disk lost | everything since the last backup, except what still waits | restore time |
| Main database lost | as the application itself | |

## Service levels

Targets to agree on and measure. **None has been measured in production, and the code alone cannot reach 99.999%.**

| Indicator | Measured by | Target |
|---|---|---|
| Report API availability | 5xx of `/api/v1/analytics/*` in `endpoints`, and an outside probe | 99.999% in the long run: 26 seconds a month |
| Important events stored | outbox rows confirmed ÷ written | 100% |
| Other events stored | 1 − `analytics_losses` ÷ received | 99.99% |
| Processing delay | health: `processing_delay` | 95% under 10 s |
| Agreement of the stores | `analytics:reconcile` | 0 hours that disagree |
| Events counted twice | the same | 0 |
| Recovery after a store returns | time until `processing_delay` is `ok` | under 5 minutes |

99.999% needs what only the infrastructure can give, and more than one of each:

- **API servers:** two or more behind a load balancer, in different zones, with deployments that replace one at a time.
- **Redis:** a primary with a replica and automatic failover (Sentinel or a managed service). Replication is asynchronous,
  so a failover can lose the last moments; the outbox covers important events. Redis Cluster does not work.
- **ClickHouse:** two replicas need `ReplicatedReplacingMergeTree` tables and Keeper, or ClickHouse Cloud. The schema here is for one
  server. While it is away, recent figures go on and older ones are `null`.
- **Main database:** replicated, with point-in-time recovery. It holds the outbox and every sign-in.
- **Workers:** on at least two servers.
- **Backups:** ClickHouse daily (`BACKUP DATABASE`), restored as a trial every few months. Redis needs no backup.

## Watching it

```bash
php artisan analytics:health          # exit code 0 ok, 1 warning, 2 critical
php artisan analytics:health --json   # everything measured
```

`GET /api/v1/analytics/health` gives platform admins the same. The scheduler runs `analytics:health --alert`
every minute: a check that begins to fail is logged as `warning` or `critical`, once an hour while it lasts, and once when
it recovers. Connect the log (or Sentry) to whatever should wake someone. **An outside monitor must watch the scheduler
itself**: it cannot report its own death.

| Check | Warning / critical |
|---|---|
| `redis`, `clickhouse`, `workers` | – / no answer, no worker for 90 s |
| `redis_eviction` | – / a policy other than `noeviction` |
| `redis_persistence` | no append-only file |
| `redis_memory` | 70% / 85%; or no limit known |
| `redis_restarts` | one within 24 hours |
| `redis_circuit` | this server could not reach Redis |
| `clickhouse_schema` | – / not up to date |
| `buffer_fill` | 40% / 80% |
| `processing_delay` | 120 s / 900 s |
| `dead_letters` | 1 / 1000 |
| `outbox_age` | 15 min / 2 h without confirmation |
| `lost_events` | 1 / 10,000 in 24 hours |
| `reconciliation` | hours that disagree |

Limits are in `config/analytics.php` under `health`. The JSON also holds, per dataset, received, refused, shed, duplicate and stored
events, retries, insert time and last error; worker heartbeats; reports built and incomplete; Ably messages and failures.

**Reconciliation.** `analytics:reconcile` runs every hour. It compares the hourly aggregates with the raw events, and the
live counters with stored plus waiting plus lost events. `--repair` builds the hours that disagree again from the raw
events; that dataset's new batches wait meanwhile. It never changes raw events.
