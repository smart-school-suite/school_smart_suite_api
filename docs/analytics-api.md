# Analytics API

Reports, live updates, and ingestion of events from other services. How it works inside is in
[analytics.md](analytics.md). Everything is under `/api/v1/analytics`; with `ANALYTICS_ENABLED=false`
it answers 503.

## Reports

```
GET /api/v1/analytics/branch/{report}                       my branch
GET /api/v1/analytics/tenant/{report}                       my university
GET /api/v1/analytics/platform/{report}                     the platform
GET /api/v1/analytics/branches/{schoolBranchId}/{report}    one branch
GET /api/v1/analytics/tenants/{schoolId}/{report}           one university
```

With `Authorization: Bearer <token>`. Who may read what: [tenant isolation](analytics.md#tenant-isolation).

| `{report}` | Holds | Scope |
|---|---|---|
| `overview` | Requests with latency, events, errors, jobs, notifications, timetable runs, active users | all |
| `realtime` | The last minutes and today, only from Redis; ignores the parameters below | all |
| `requests` | Requests over time, by status and client application | all |
| `endpoints` | Busiest endpoints with error rate and latency | all |
| `users` | Active now by type and application, distinct users per day | all |
| `features` | Business events over time and by name | all |
| `errors` | Errors over time, by class, and grouped by place in the code | all |
| `jobs` | Outcomes, duration and waiting time of jobs | all |
| `notifications` | Steps per channel, provider acceptance | all |
| `scheduler` | Timetable runs by engine | all |
| `branches` | Compares branches | university, platform |
| `tenants` | Compares universities | platform |
| `database` | Queries, slow queries, errors per connection | platform |
| `system` | Queue backlog, host gauges, custom metrics, buffers | platform |

| Parameter | Values | Default |
|---|---|---|
| `period` | `1h`, `3h`, `24h`, `7d`, `14d`, `30d`, `90d`, `365d` | `24h` |
| `from`, `to` | A date (UTC) or a time with an offset; replaces `period` | |
| `interval` | `minute`, `five_minute`, `hour`, `day` | Chosen from the period |
| `limit` | 1 to 100 rows in rankings | 20 |

Example: `GET /api/v1/analytics/branch/requests?period=7d&interval=day`

```json
{
  "success": true,
  "data": {
    "range": { "from": "2026-01-01T00:00:00Z", "to": "2026-01-09T00:00:00Z", "interval": "day" },
    "totals": {
      "requests": 18250, "client_errors": 310, "server_errors": 12, "error_rate": 0.07,
      "average_ms": 84.2, "p50_ms": 46.5, "p95_ms": 231.4, "p99_ms": 890.2
    },
    "series": [ { "at": "2026-01-01T00:00:00Z", "requests": 2100 } ],
    "by_status": [ { "status": "200", "requests": 17928 } ],
    "by_application": [ { "application": "desktop", "requests": 12040 } ]
  },
  "meta": {
    "complete": true,
    "unavailable": [],
    "sources": { "series": { "redis": { "from": "2026-01-01T00:00:00Z", "to": "2026-01-09T00:00:00Z" } } },
    "generated_at": "2026-01-08T10:15:00Z"
  }
}
```

(Figures invented, objects shortened.)

- Periods are widened to whole buckets, so `7d` by day shows eight days, the first and last included.
- Rates are percentages. Percentiles are estimates, interpolated within a latency bucket.
- `null` means *not known* or no data, `0` means none. A dashboard should show them differently.
  `delivered` in the notification figures is always `null` today: no provider reports it.
- **Show a notice when `meta.complete` is `false`:** a store in `meta.unavailable` could not be read, or
  older events are still waiting to be stored.

| Status | Meaning |
|---|---|
| 401 / 403 | Not signed in / may not read this scope |
| 404 | No such report |
| 422 | Invalid period, interval or limit |
| 429 | More than `ANALYTICS_QUERY_RATE_PER_MINUTE` requests |
| 503 | Analytics are off, or no store can be read |

## Live updates

With `ANALYTICS_PUBLISHING_ENABLED=true` a process sends each active scope a snapshot every 10
seconds, if anything changed. Single events are never sent.

| Laravel channel | Ably channel | For |
|---|---|---|
| `private-analytics.platform` | `private:analytics.platform` | Platform admins |
| `private-analytics.tenant.{schoolId}` | `private:analytics.tenant.{schoolId}` | University admins |
| `private-analytics.branch.{schoolBranchId}` | `private:analytics.branch.{schoolBranchId}` | School admins with the permission |

The event is `analytics.updated` (`.analytics.updated` in Laravel Echo). Its data are those of the
`realtime` report plus `scope`:

```json
{
  "scope": { "level": "branch", "id": "…" },
  "seq": 1767867300123,
  "requests_per_second": 3.4,
  "active_users": { "5": 41, "15": 80, "60": 133 },
  "last_5_minutes": { "requests": 1020, "server_errors": 0, "p95_ms": 231.4, "events": 12, "errors": 0, "jobs_failed": 0 },
  "today": { "requests": 40210, "events": 312, "errors": 4 },
  "requests_per_minute": [ { "at": "2026-01-08T10:01:00Z", "requests": 201, "errors": 0 } ],
  "top_endpoints_this_hour": [ { "endpoint": "GET /api/v1/…", "requests": 4100 } ]
}
```

**Signing in.** `GET /api/v1/analytics/ably-token` returns an Ably token whose capability holds only the
analytics channels this user may follow, besides those they already had. The app's existing Ably token includes them too.

**Connecting and reconnecting:**

1. Subscribe to the channel, keeping the messages that arrive.
2. Load the `realtime` report and show it.
3. Show a message only if its `seq` is higher than the one shown.
4. After a disconnection longer than about two minutes (Ably no longer replays), do step 2 again.

Every message is a whole snapshot, so a missed one needs no repair. Without Ably, polling `realtime`
every 10 seconds gives the same.

A platform admin's token covers the platform channel, not every university; use the
`tenants/{schoolId}/realtime` report for one of them.

## Ingestion for other services

For services outside Laravel, first of all a Python (FastAPI) timetable scheduler.

> **Not in use yet.** This repository has settings for a Python scheduler but nothing calls it: the PHP
> engines generate the timetables. The endpoint is implemented and was tested with the client below,
> not with the scheduler itself.

`POST /api/v1/analytics/ingest`, at most 500 events and 1 MB.

| Header | Value |
|---|---|
| `X-Analytics-Source` | `timetable-scheduler` |
| `X-Analytics-Timestamp` | Unix time in seconds; at most 5 minutes off |
| `X-Analytics-Signature` | Hex HMAC-SHA256 of `{timestamp}.{raw body}` with the shared secret |

The secret is `ANALYTICS_INGEST_SCHEDULER_SECRET` on this side. Without it every request is refused.
Another service needs an entry in `ingest.sources` of `config/analytics.php`, with its own secret and
the event names it may send.

The body is `{"events": [ … ]}` in the [event contract](analytics.md#event-contract). Required are
`event_id`, `event_name` and `occurred_at`. `school_branch_id` must be a known branch. The university is looked up from it:
a `tenant_id` is ignored, as are `source` and `environment`.

### Timetable events

| `event_name` | When |
|---|---|
| `scheduler.requested` | A run was accepted |
| `scheduler.completed` | A complete timetable |
| `scheduler.partial` | A timetable with something left out |
| `scheduler.infeasible` | The constraints cannot all be met |
| `scheduler.failed` | The run broke |

| Property | Meaning |
|---|---|
| `engine` | Required: `semester`, `exam`, `resit`... |
| `run_id` | The same for all events of one run |
| `duration_ms` | On all events that end a run |
| `score`, and counts such as `courses`, `teachers`, `halls`, `slots`, `placed`, `unplaced`, `iterations` | Optional, numbers only |
| `reason` | On failure: a short code, not a message or stack trace |

**Never send** names, the timetable itself, the constraints, or anybody's availability.

### Answer

202 with a result for each event:

```json
{
  "data": {
    "accepted": 1, "duplicates": 1, "rejected": 1, "overloaded": 0,
    "results": [
      { "index": 0, "event_id": "…", "status": "accepted" },
      { "index": 1, "event_id": "…", "status": "duplicate" },
      { "index": 2, "event_id": "…", "status": "rejected", "reason": "This source may not send this event." }
    ]
  }
}
```

| Result | Do |
|---|---|
| `accepted`, `duplicate` | Nothing; both mean the event is there |
| `rejected` | Do not repeat; fix the event |
| `overloaded` | Send again later with the same `event_id` |
| HTTP 401, 413, 422 | Do not repeat; the request is wrong |
| HTTP 429, 5xx, no answer | Send the same events again, waiting longer each time; honour `Retry-After` |

### Python client

Needs only the standard library. Call it from a background task (FastAPI's `BackgroundTasks`), never before answering
the request, and keep events that could not be sent.

```python
import hashlib, hmac, json, os, time, urllib.error, urllib.request, uuid
from datetime import datetime, timezone

URL = os.environ["SSS_ANALYTICS_URL"]            # https://.../api/v1/analytics/ingest
SECRET = os.environ["SSS_ANALYTICS_SECRET"]      # = ANALYTICS_INGEST_SCHEDULER_SECRET


def event(name, branch_id, **properties):
    return {
        "event_id": str(uuid.uuid4()),           # keep it when sending again
        "event_name": name,
        "event_version": 1,
        "occurred_at": datetime.now(timezone.utc).isoformat(),
        "school_branch_id": branch_id,
        "properties": properties,
    }


def send(events, attempts=5):
    body = json.dumps({"events": events}).encode()
    for attempt in range(attempts):
        timestamp = str(int(time.time()))
        signature = hmac.new(SECRET.encode(), timestamp.encode() + b"." + body, hashlib.sha256).hexdigest()
        request = urllib.request.Request(URL, data=body, headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "X-Analytics-Source": "timetable-scheduler",
            "X-Analytics-Timestamp": timestamp,
            "X-Analytics-Signature": signature,
        })
        try:
            with urllib.request.urlopen(request, timeout=5) as response:
                return json.load(response)["data"]   # look at "rejected" and "results"
        except urllib.error.HTTPError as error:
            if error.code not in (429, 500, 502, 503, 504):
                raise                                # 401, 413, 422: repeating will not help
        except (urllib.error.URLError, TimeoutError):
            pass
        time.sleep(min(60, 2 ** attempt))
    return None                                      # keep the events and try later
```

```python
send([event("scheduler.completed", branch_id, engine="semester", run_id=run_id, duration_ms=4200, courses=30)])
```
