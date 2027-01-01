# Analytics engine

Records what happens on the platform (API requests, business events, errors, jobs, database use,
notifications, timetable runs, host metrics) and answers questions about it for the platform, one
university or one branch. The code is in [`app/AnalyticsEngine`](../app/AnalyticsEngine).

It is **off by default**. With `ANALYTICS_ENABLED=false` no middleware, listener or scheduled command
is registered, and nothing connects to Redis or ClickHouse.

- [analytics-operations.md](analytics-operations.md): set-up, variables, workers, recovery, checklists,
  and **what has and has not been tested**
- [analytics-reliability.md](analytics-reliability.md): guarantees, what happens when something fails,
  monitoring, service levels
- [analytics-api.md](analytics-api.md): the report API, live updates through Ably, and the ingestion
  API for other services

This is not the schools' own statistics. `app/Analytics`, `app/Events/Analytics` and the
`*-stats` endpoints (fees collected, exam results...) are separate and unchanged.

## Contents

[Architecture](#architecture) · [Components](#components) · [Recording events](#recording-events) ·
[Event contract](#event-contract) · [What is recorded](#what-is-recorded-automatically) ·
[Redis](#redis) · [Batches](#life-of-a-batch) · [ClickHouse](#clickhouse) ·
[Reading](#reading) · [Tenant isolation](#tenant-isolation) · [OpenTelemetry](#opentelemetry) ·
[Known limits](#known-limits)

## Architecture

```
 WRITE                                                         READ

 request / job / command                                       report API        analytics:publish
        │  Analytics::track(), recorders                          │                   │
        ▼                                                         ▼                   │
 EventCollector     in memory, for this request            AnalyticsQueryService      │
        │  after the response is sent                      access check, cache        │
        ▼                                                         │                   │
 EventIngestor ◄── POST /analytics/ingest                         ▼                   │
        │           (signed, other services)               AnalyticsReader ◄──────────┘
        ▼                                                    │           │            │
 ┌─────────────────── Redis ────────────────────┐            │ recent    │ older      ▼
 │ one atomic script per group of events:       │◄───────────┘           │       Ably channels
 │  · buffer: one stream per dataset            │                        │
 │  · live counters, breakdowns, active users   │                        │
 └──────────────────────┬───────────────────────┘                        │
                        │  analytics:work: leased batches                │
                        ▼                                                │
 ┌───────────────── ClickHouse ─────────────────┐                        │
 │ 8 raw tables → 2 hourly aggregates           │◄───────────────────────┘
 └──────────────────────────────────────────────┘
```

The two sides share only the event contract, the names of the measures and the key names.

Why it is built this way:

- **Nothing waits for analytics.** Tracking an event adds an object to an array. Redis is reached
  after the response was sent, ClickHouse only by the worker.
- **One script stores an event and counts it.** An event is therefore in both the buffer and the live
  counters, or in neither, and an event id seen before is ignored by both.
- **Redis Streams, not lists.** A batch is a fixed range of the stream that stays in place until
  ClickHouse has confirmed it. A worker that dies loses nothing: its batch is handed out again with the
  same id and the same records.
- **Counts per latency bucket instead of percentiles.** Counts can be added over time and across the
  two stores; percentiles cannot.

## Components

| Part | Responsibility |
|---|---|
| `Facades/Analytics`, `AnalyticsManager` | What application code calls. Never throws |
| `Events/` | The contract: `EventFactory` validates, `PropertySanitizer` removes secrets and personal data, `DatasetRules` checks technical events |
| `Context/` | Who and what an event belongs to; `TenantDirectory` finds the university of a branch |
| `Recorders/`, `Http/RecordHttpRequest` | Turn framework events into analytics events |
| `Instrumentation` | Registers all of these, only when analytics is enabled |
| `Buffer/` | Collector, ingestor, Redis buffer and its Lua scripts, `BatchProcessor` |
| `Live/` | What an event adds to the live counters, the key names, the latency histogram |
| `Storage/` | ClickHouse connection, inserts, row mapping, schema installer |
| `Query/` | Access rules, periods, which store answers what, the reports |
| `Reliability/` | Outbox, loss ledger, reconciliation, what the worker does besides batches |
| `Monitoring/` | Health report and counters |
| `Broadcasting/` | Live updates through Ably |
| `Console/` | `analytics:*` commands |

`AnalyticsServiceProvider` connects them, see [Connecting the engine](#connecting-the-engine). ClickHouse is reached through the installed
`laravel-clickhouse/laravel-clickhouse` package, on the `clickhouse` connection of
`config/database.php`. The engine adds only connect and read timeouts, because the package's own
default waits forever.

## Connecting the engine

**The engine is built but not connected.** The application does not load its provider, no code sends events,
and it has no routes, commands, schedule or tables in a running app. To connect it:

1. Add `App\Providers\AnalyticsServiceProvider::class` to `bootstrap/providers.php`. This brings the routes
   under `api/v1/analytics`, the channels, the `analytics_outbox` migration (`database/analytics`), the commands
   and, with `ANALYTICS_ENABLED=true`, the schedule and the automatic recording.
2. Add the permission `schoolAdmin.systemAnalytics.view` (guard `schooladmin`) to `PermissionSeeder`.
3. Copy `docker/laravel-analytics-*.conf` in the `Dockerfile`, and start them and
   `analytics:clickhouse-install` from `docker/entrypoint.sh`.
4. Add the channels of `AnalyticsAuthorizer::liveScopes()` to `AblyService::capability()`.
5. Allow the headers `X-SSS-Application`, `X-SSS-Version` and `traceparent` in `config/cors.php`.
6. Call `Analytics::track()` and `critical()` where things happen, and wrap timetable runs in `SchedulerRunRecorder`.

Commits `bdfedf06` and `b3c23b8e` contain an earlier version of steps 2 to 6. Then follow
[analytics-operations.md](analytics-operations.md).

## Recording events

```php
use App\AnalyticsEngine\Facades\Analytics;

Analytics::track('examination.published', ['exam_id' => $exam->id, 'candidates' => 120]);
```

User, branch, university, client application and trace are filled in. Inside a database transaction the
event is recorded when it commits, and not at all if it is rolled back.

| Method | Use |
|---|---|
| `track($name, $properties, $context, $version, $eventId, $occurredAt)` | A business event |
| `trackMany([[name, properties, context], ...])` | Several at once |
| `critical($name, $properties, $context)` | An event that must not be lost. Call it **inside** the transaction of the business change: it is written to the table `analytics_outbox` with it (one insert, about 0.2 ms) and kept there until ClickHouse has it |
| `increment($metric, $by, $labels)` | A counter |
| `gauge($metric, $value, $labels, $unit)` | The current value of something |
| `timing($metric, $ms, $labels)` | A duration |
| `recordMetric($metric, $value, $kind, $unit, $labels)` | The general form of the three above |
| `exception($e)` | An exception you caught; unhandled ones are recorded already |
| `recordHttpRequest(...)` | Only for traffic that does not pass the middleware |
| `flush()` | Send now; needed only in long loops of your own |

### Adding an event

1. **Name it** `module.what_happened`, lower case, past tense: `hall.created`. The first word gives the
   category through `events.categories` in [`config/analytics.php`](../config/analytics.php); a word
   not listed there is `general`.
2. **Call `track()` where the change has succeeded**, in the service, not the controller.
3. **Properties:** ids, counts, flags, amounts. No names, e-mail addresses, phone numbers, tokens or
   payment details. The sanitizer removes what it recognises, but it is a safety net, not permission.
4. **The user is not signed in yet?** Pass `AnalyticsContext::forUser($user)` as the context.
5. **The code may run twice for the same fact** (a retried job)? Pass your own UUID as `$eventId`.
6. **Changing the properties later:** adding one needs nothing. When one changes meaning, raise
   `$version` and keep the name.
7. **Test it:** use the `Tests\Concerns\UsesAnalytics` trait, call `enableAnalytics()`, then look at
   `recorded(Dataset::ApplicationEvents)`.

Metric labels must have few distinct values (a queue name, a type). Never put ids of people or records in them.

### Events recorded today, and what is left

| Event | Where |
|---|---|
| `authentication.login` | `ValidateOtpService` of school admins, students and teachers |
| `student.registered`, `academic_year.created` | Listeners on the existing domain events |
| `result.published` / `.scheduled`, `resit_result.published` / `.scheduled` | `ExamResultService`, `ResitResultService` |
| `election.published`, `election.results_published` | `ElectionService`, `ElectionResultService` |
| `tuition_fee.paid` | `TuitionFeePaymentService` |
| `scheduler.*` | The four timetable generation jobs and the preference preview |

`tuition_fee.paid`, `student.registered`, published results and `election.results_published` are `critical()`.

These are representative, not complete. Suggested next places, each one `track()` call:

| Module | Service | Events |
|---|---|---|
| Fees | `RegistrationFee/`, `AdditionalFee/`, `ResitExam/` payments, `TuitionFee/` reversals | `registration_fee.paid`, `additional_fee.paid`, `resit.paid`, `tuition_fee.reversed` |
| Examinations | `Exam/`, `ExamEvaluation/` | `examination.created`, `examination.marks_submitted` |
| Timetables | `ExamTimetable/`, `SemesterTimetable/` | `exam_timetable.published`, `semester_timetable.published` |
| Communication | `Announcement/`, `SchoolEvent/` | `announcement.published`, `school_event.published` |
| People | `Teacher/`, `Parent/`, `SchoolAdmin/`, `RBAC/` | `teacher.created`, `parent.created`, `rbac.permission_granted` |
| Progress | `Promotion/`, `Graduation/` | `promotion.completed`, `graduation.confirmed` |

**Elections:** never record who voted or for whom. `VoteCastEvent` is deliberately not recorded.

The admin and student action events (`AdminActionEvent`, `StudentActionEvent`) are not used as a
source: one action can raise both and would be counted twice.

## Event contract

| Field | Type | Meaning |
|---|---|---|
| `event_id` | UUID | Unique; the same id twice is the same event |
| `event_name` | string | `module.what_happened`, at most 100 characters |
| `event_category` | string | Decides the dataset (below) |
| `event_version` | integer | Version of the properties, from 1 |
| `occurred_at` | UTC, milliseconds | When it happened. Refused if older than 7 days or more than 5 minutes ahead; less than that ahead becomes the time of receipt |
| `received_at` | UTC, milliseconds | When the engine got it |
| `tenant_id` | string or null | The university: `schools.id` |
| `school_branch_id` | string or null | The branch: `school_branches.id` |
| `user_id`, `user_type` | string or null | Id, and `student`, `teacher`, `schoolAdmin`, `appAdmin` or `parent` |
| `session_id` | string or null | A keyed hash of the access token's id |
| `source` | string | `laravel-api`, `laravel-worker`, `laravel-console`, or the ingesting service |
| `environment` | string | `APP_ENV` |
| `application`, `application_version` | string or null | The client, from `X-SSS-Application` and `X-SSS-Version` |
| `trace_id` | string or null | See [OpenTelemetry](#opentelemetry) |
| `properties` | object | At most 50 keys, 3 levels, 8 KB |

An event holds no Laravel model, so other services can send the same format. Invalid events are logged
and dropped (the ingestion API reports them back instead).

| Dataset = table | Events |
|---|---|
| `http_requests` | university, branch, hour, route |
| `application_events` | university, branch, event, hour |
| `application_errors` | university, branch, hour |
| `background_jobs` | university, branch, job, hour |
| `database_metrics` | event, connection, hour |
| `notification_events` | university, branch, hour |
| `scheduler_events` | university, branch, hour |
| `system_metrics` | event, hour |

## What is recorded automatically

- **HTTP.** Method, route *template*, status, duration, sizes. Never the URL, query string, headers or
  bodies. An address that matches no route is `(unmatched)`.
- **Errors.** Class, file and line, the route or job. Not the message, which can quote personal data
  (`ANALYTICS_CAPTURE_ERROR_MESSAGES` turns it on, redacted). Answers with a 4xx `AppException` are not errors.
  Sentry stays the place for details.
- **Jobs.** Dispatch, waiting time, duration, outcome. A job keeps the user, branch and trace of
  whoever dispatched it. The engine's own jobs and commands are not recorded.
- **Database.** For each request or job, one summary per connection (MySQL and MongoDB): queries, time,
  slow queries, transactions. Slow queries also one by one, as a fingerprint and a statement in which
  every value is replaced by `?`. For MongoDB only the command and collection.
- **Notifications.** *Accepted by the provider is not delivered to the device.* No provider in use
  reports delivery, so `notification.delivered` exists in the contract but nothing records it.
- **Timetable generation.** Today the PHP engines in `app/Schedular` generate timetables, and their runs
  are recorded with sizes and scores: no names, no timetable. An external scheduler can send the same
  events, see [analytics-api.md](analytics-api.md#ingestion-for-other-services).
- **System.** Every minute: queue backlog, buffer lengths, MySQL connections, Redis memory, load,
  memory, disk.

## Redis

Redis 6.2 or later, a single server or replicated. Redis Cluster is not supported: a script touches
keys of several slots. All names start with the application's Redis prefix, then:

| Key | Type | Holds | Lifetime |
|---|---|---|---|
| `analytics:buffer:{dataset}` | stream | Events waiting for ClickHouse | Until stored; at most `ANALYTICS_BUFFER_MAX_LENGTH` |
| `analytics:leases:{dataset}` | sorted set | Open batches by the time they may be taken over | Until stored |
| `analytics:batches:{dataset}` | hash | Range, attempts and errors of each open batch | Until stored |
| `analytics:state:{dataset}` | hash | How far the stream has been divided into batches | Permanent, tiny |
| `analytics:dead:{dataset}` | stream | Records ClickHouse refused | Until replayed or purged; at most `ANALYTICS_DEAD_LETTER_MAX_LENGTH`. Each has its reason, errors, attempts and times |
| `analytics:seen:{event_id}` | string | Ids of events that can arrive twice | `ANALYTICS_DEDUPE_TTL` (1 day) |
| `analytics:live:counters:{scope}:{bucket}:{start}` | hash | Counters of one time bucket | See below |
| `analytics:live:breakdown:{dimension}:{scope}:{hour}` | hash | Per endpoint, event, job... in one hour | 26 h; at most 1000 members, the rest as `__other__` |
| `analytics:live:users:{scope}:{day}` | HyperLogLog | Distinct users of a day | 15 days |
| `analytics:active:{scope}:{filter}` | sorted set | Users by last request | Longest window (60 min) |
| `analytics:live:gauges` | hash | Latest value of each gauge | 1 day |
| `analytics:live:scopes` | sorted set | Scopes by last event, for the publisher | 1 day |
| `analytics:live:epoch` | string | When counting began; part of the name of every counter (`…@{epoch}`) | Permanent |
| `analytics:live:manifest@{epoch}` | sorted set | The counters that must exist, by expiry | The epoch |
| `analytics:live:retired` | set | Ended epochs, whose counters the worker deletes | Short |
| `analytics:late` | hash | How many waiting events happened long before they arrived | Until stored |
| `analytics:losses`, `analytics:workers`, `analytics:pressure` | hash, string | Losses not yet in ClickHouse, heartbeats, whether memory is short | Short |
| `analytics:cache:*`, `analytics:publisher:*` | string | Report cache, branch → university, publisher state | Seconds to 1 hour |
| `analytics:health` | hash | Totals: accepted, stored, shed, refused, duplicates | Permanent, tiny |

A `{scope}` is `platform`, `tenant:{id}` or `branch:{id}`.

| Bucket | Kept | Scopes |
|---|---|---|
| 1 second | 3 min | platform, university |
| 1 minute | 3 h | all |
| 5 minutes | 25 h | all |
| 1 hour | 3 days | all |
| 1 day | 15 days | all |

**Memory.** Everything is bounded: buffers by length, everything else by lifetime and member limits.
Measured with synthetic requests, an event in the buffer takes about 660 bytes, so one full buffer of
200,000 takes about 130 MB. Eight full buffers (ClickHouse away for a long time under heavy traffic)
would take about 1 GB. Live keys for 50 universities and 200 branches took under 3 MB for one hour of traffic.

**The Redis server must use `maxmemory-policy noeviction`.** With an evicting policy Redis may silently
delete a buffer.

**When a buffer fills up:**

| Fill | Requests, database and system metrics | Business events, jobs, errors... | Critical events |
|---|---|---|---|
| under 80% | stored | stored | stored |
| 80% to 100% | *shed*: counted live, not stored | stored | stored |
| full | shed | kept in the outbox table | wait in the outbox table |

The same levels apply to the memory of the whole server (`ANALYTICS_REDIS_SHED_AT`, `_STOP_LIVE_AT`), if its limit is known.

## Life of a batch

```
        append                    claim                       insert OK
waiting ───────► in the stream ─────────► leased (batch id) ────────────► settled: removed
                                   ▲         │
                                   │         ├─ ClickHouse unreachable ──► waits 1–300 s, no limit on attempts
                                   │         ├─ ClickHouse refuses it ───► waits; after 5 attempts: halved until the
                                   │         │                              bad records are found → dead letters
                                   │         └─ worker dies ─────────────► lease ends after 120 s
                                   └───────── same id, same records ◄────┘
```

- A batch forms when a dataset has enough records (requests 5000, events 2000, system metrics 5000...)
  or when the oldest has waited 5 seconds. `analytics:flush` does not wait.
- Any number of workers can run. Claiming is atomic, so a batch has one owner at a time.
- Waiting times double from 2 to 300 seconds, with jitter so workers do not return together.
- "Unreachable" includes overload, timeouts, wrong credentials and tables that are not installed yet: none
  of these is the data's fault. "Refused" means ClickHouse rejected the rows.
- A record that cannot be read becomes a dead letter alone; the rest of its batch is stored.

**Delivery is at least once, not exactly once.** Repeats are then removed where possible:

| Repeat | Removed by |
|---|---|
| A batch inserted twice because the answer was lost | ClickHouse, by `insert_deduplication_token` = batch id, in the raw tables and the hourly aggregates (last 10,000 inserts per table) |
| An event sent twice with the same id (ingested, critical, or with your own id) | Redis, for a day |
| Anything else, also after Redis lost its memory | The worker asks ClickHouse for the ids of a batch before it inserts it |

More: [analytics-reliability.md](analytics-reliability.md#guarantees).

## ClickHouse

Schema: [`database/clickhouse`](../database/clickhouse), applied by `php artisan analytics:clickhouse-install`,
which records what it applied in `analytics_schema`. It is separate from `php artisan migrate` so that a
missing ClickHouse can never stop a deployment. To change the schema, add a new numbered file; never edit an applied one.

| Table | Sorted by | Kept |
|---|---|---|
| `http_requests` | university, branch, hour, route | 90 days |
| `application_events` | university, branch, event, hour | 2 years |
| `application_errors` | university, branch, hour | 180 days |
| `background_jobs` | university, branch, job, hour | 180 days |
| `database_metrics` | event, connection, hour | 30 days |
| `notification_events` | university, branch, hour | 1 year |
| `scheduler_events` | university, branch, hour | 2 years |
| `system_metrics` | event, hour | 30 days |
| `http_requests_hourly` | university, branch, hour, route, method, status, application | 2 years |
| `application_events_hourly` | university, branch, hour, category, event, user type | 5 years |

- Partitions are months, never universities: thousands of small partitions would slow everything down.
- The hourly tables are filled by materialized views while raw rows arrive.
- Change a retention variable and run `analytics:clickhouse-install` again to apply it.

**Inserts:** one HTTP request per batch, as a `JSONEachRow` stream through the package's
`insertUsingFormat()`. Nothing is inserted event by event and no value is escaped into SQL.
`async_insert` is off, because an insert must be confirmed before the batch leaves Redis.

## Reading

`AnalyticsQueryService::run($user, $report, $scope, $range)` is the only entrance: it checks access,
looks in the cache, and asks `AnalyticsReader`. There is no way to pass a query, table or column.

**Which store answers.** Every event is in Redis *and*, seconds later, in ClickHouse. `SourcePlan`
cuts the period at one instant, on a bucket border, so each instant is read from exactly one store:

```
 from                         boundary                       to
  │──────── ClickHouse ──────────│─────────── Redis ──────────│

 boundary = the oldest bucket Redis still has completely
          = max(now − lifetime of the bucket + 60 s, when counting began), rounded up
```

A period that Redis covers entirely never touches ClickHouse, and an old one never touches Redis. If
Redis is emptied, or a single counter is missing, counting begins anew and ClickHouse answers for the time before.

**Events still waiting in Redis** are added to what ClickHouse answers, except those whose ids it already has. 7,000 stored
and 3,000 waiting events are 10,000. With more than `ANALYTICS_QUERY_MAX_PENDING` waiting, the report says that they are not included.

Exceptions: distinct users come from one store alone, because distinct counts cannot be added.
Percentiles per endpoint, error groups and slow queries come only from ClickHouse, some seconds behind.

**When a store is down** the report holds what the other has, with `meta.complete: false` and the
missing store in `meta.unavailable`; values it alone knows are `null`. If neither answers: 503. Every reason is listed in
[analytics-api.md](analytics-api.md#meta).

**Limits:** 400 days, 1500 points, 100 rows, 8 seconds and 1 GB per ClickHouse query, 120 reports
per user and minute. Reports are cached for 5 seconds when they include the present, otherwise for 5 minutes.

All buckets are UTC. A "day" begins at 01:00 in Douala.

## Tenant isolation

- **Writing.** The branch comes from the signed-in user (through `IdentifyTenant`), the university from
  the branch. Nothing a client sends is used. The ingestion API looks the university up and ignores a `tenant_id`.
- **Reading.** `AnalyticsAuthorizer` decides, on every call, inside the query service. Routes and Ably
  channels ask the same class:

| Who | May read |
|---|---|
| App admin listed in `ANALYTICS_PLATFORM_ADMIN_IDS` | Everything |
| School admin listed in `ANALYTICS_TENANT_ADMIN_IDS` | Their own university and its branches |
| School admin with the permission `schoolAdmin.systemAnalytics.view` | Their own branch |
| Everyone else, including students, teachers and other app admins | Nothing |

- The two lists are configuration, not permissions: access that reaches beyond one branch is given by
  whoever runs the platform, not inside the app.
- The branch permission is seeded and, like every school admin permission, given to `schoolSuperAdmin`.
- The scope is part of every Redis key, ClickHouse condition and cache key.
- Reports hold totals. No report returns a user id or name.
- As a second barrier, ClickHouse itself can hide the rows of others: see
  [row policies](analytics-operations.md#row-policies).

## OpenTelemetry

No tracer is installed, and this engine does not add one. `trace_id` is taken from an active
OpenTelemetry span if the SDK is ever installed, otherwise from the `traceparent` header, otherwise from
Sentry's trace. A dashboard can therefore link an event to its trace once traces exist.
Collecting traces would need the OpenTelemetry PHP SDK, instrumentation and a Collector.

## Known limits

- An event that is not critical is lost if the PHP process is killed between the response and the write to Redis.
- Distinct users per day from ClickHouse do not include waiting events; the report says so.
- `Queue::bulk()` raises no event in Laravel, so jobs dispatched that way have no `job.dispatched`; their
  processing is recorded.
- Errors that code catches and does not report are not seen, unless it calls `Analytics::exception()`.
- No client sends `X-SSS-Application` yet, so all requests show as `unknown`. The apps need to send
  `desktop`, `student-mobile`, `teacher-mobile` or `web`; CORS already allows the header.
