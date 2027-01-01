# Notifications: in-app, Ably and push

Every notification reaches the user through up to three channels:

| Channel | What it is for | Source of truth? |
|---|---|---|
| **In-app** (`notifications` table, Laravel `database` channel) | The notification list in every app: unread/read, pagination, delete | **Yes.** Everything else points at this row's id |
| **Ably** (Laravel `broadcast` channel, `BROADCAST_CONNECTION=ably`) | Live updates while an app is open (desktop today) | No. Missed while offline; the list fills the gap |
| **Push** (FCM HTTP v1) | Phones, when the app is in the background or closed | No. Best effort, recorded in `push_deliveries` |

The three are independent: if one fails, the other two still deliver, and turning push off (`FCM_ENABLED=false`, or a user's preference) does not affect the other two.

## How a notification flows

```
Domain action (exam results published, fee billed, timetable published…)
  └─ service dispatches a queued job (app/Jobs/NotificationJobs/*)
       └─ Notification::send($recipients, new SomeNotification(...))     ShouldQueue
            ├─ queued job per channel: database  → notifications row (id = UUID)
            │     └─ NotificationSent event → QueuePushForDatabaseNotification
            │           └─ PushDispatcher: pushable category? FCM on? has a device?
            │                 └─ SendPushNotification job (queue "push")
            │                       └─ per device: claim push_deliveries row → FCM → record result
            ├─ queued job per channel: broadcast → Ably  private:App.Models.{Type}.{id}
            └─ queued job per channel: fcm (only if via() lists it) → FcmChannel → PushDispatcher
```

Laravel queues **one job per channel** for each recipient, and every channel gets the **same notification id**. So:

- the Ably payload's `id`, the push's `data.notification_id` and the in-app row's `id` are identical, which is how the apps show a notification once;
- a failing channel retries on its own without repeating the others.

Nothing in an HTTP request talks to FCM or Ably: the request queues jobs, and workers do the network calls.

### Which notifications are pushed

Every notification gets a **category** (`config/push.php`) from its data `type`, or from its class name when it has none. Categories in `push_categories` are pushed: exams, timetable, fees, announcements, events, academic, elections, teaching and account. The `activity` category covers admin records such as "a student was created" or "a department was deleted": these stay in-app and on Ably, but don't buzz a phone. A notification class that lists `'fcm'` in `via()` is always pushed.

To push a new notification type, give it a `type` in `toArray()`/`toDatabase()` and map that type to a category in `config/push.php`.

### What a push contains

Built from the same array as the in-app row:

```json
{
  "token": "<device token>",
  "notification": { "title": "Results are out", "body": "Your CA results are available." },
  "data": {
    "notification_id": "9b2f6c1e-…",          // = notifications.id = Ably "id"
    "type": "exam_results_available",
    "category": "exams",
    "exam_id": "…"                             // only keys ending in _id, plus "route" and "transaction_reference"
  },
  "android": { "priority": "high", "ttl": "86400s",
               "notification": { "channel_id": "sss-general", "tag": "<notification_id>",
                                 "sound": "default", "notification_priority": "PRIORITY_HIGH",
                                 "default_vibrate_timings": true, "visibility": "PRIVATE" } },
  "apns": { "headers": { "apns-priority": "10", "apns-collapse-id": "<notification_id>" },
            "payload": { "aps": { "sound": "default" } } }
}
```

All `data` values are strings. Amounts, names and free text are left out of `data`, because FCM and the phone's OS can read it; the app loads details over the authenticated API. The title and body are what the in-app list shows, with HTML and `**markdown**` stripped.

## Student notifications

Students are told about everything that concerns them. All of these go through `App\Services\Notification\StudentNotifier` and extend `App\Notifications\Student\StudentNotification`, so they share one shape: `{type, title, body, route?, ...ids}`. The body marks key values with `**bold**`; push strips it. Amounts are formatted with the branch's currency ("XAF 50,000").

Rules:

- **Only after commit.** Notifications are queued with `afterCommit()`, so a payment that fails or rolls back is never announced. Calling the notifier inside the transaction is safe.
- **Never in the way.** The notifier catches and logs its own errors (`Student notification not sent`). A payment never fails because a notification could not be built.
- **Only the student's branch.** Recipients are always filtered to the branch of the record.
- **Never by email.** Students get notifications in the app only: the in-app list, live over Ably, and as a push. `App\Listeners\Notification\KeepStudentNotificationsInApp` cancels the mail channel for any notification sent to a student, whatever its `via()` says. The notification's other channels still go out. Teachers and school admins who receive election notifications still get them by email. Account emails (sign-in codes, password resets) are sent with `Mail::to()`, not as notifications, and are unaffected.

| When | Type | Who | Opens |
|---|---|---|---|
| Tuition payment recorded (single or bulk) | `tuition_fee_payment_received` | the student | Transactions |
| Additional fee payment | `additional_fee_payment_received` | the student | Additional fees |
| Registration fee payment | `registration_fee_payment_received` | the student | Registration fee |
| Resit fee payment | `resit_fee_payment_received` | the student | Resit |
| Any of those reversed | `{tuition,additional,registration,resit}_fee_payment_reversed` | the student | the matching page |
| Additional fee charged (single or bulk billing) | `additional_fee_charged` | the student | Additional fees |
| Additional fee amount or due date changed | `additional_fee_updated` | the student | Additional fees |
| Tuition installments set / changed | `fee_schedule_available` / `fee_schedule_updated` | the specialty's students | Fee structure |
| Exam timetable created or activated / edited or replaced | `exam_timetable_published` / `exam_timetable_updated` | the exam's candidates | the exam timetable |
| Resit timetable created or activated / changed | `resit_timetable_published` / `resit_timetable_updated` | the resit candidates | Resit |
| Class timetable activated / replaced | `timetable_available` / `timetable_updated` | the specialty's enrolled students | Schedule |
| Exam results published (with the number of courses to resit) | `exam_results_available` | the exam's candidates | the results |
| Resit results published | `exam_resit_results_available` | the resit candidates | the results |
| Promotion decided | `student_promoted` / `student_repeating` | the student | Home |
| Graduation confirmed (alumni) | `student_graduated` | the student | Home |
| Announcement published | `announcement` | its student recipients | the announcement |
| School event published | `school_events` | its student invitees | the event |
| Election applications / voting open, results out | `election_application_open` / `election_voting_open` / `election_results_published` | the election's participants | Elections |
| Candidacy approved / not approved (with the reason given) | `candidacy_approved` / `candidacy_rejected` | the applicant | Applications |
| Elected | `election_winner` | each winner | Election results |
| Subscription activated / ending soon | `subscription_activated` / `subscription_renewal_reminder` | the student | Notifications |

Every type is mapped to a push category in `config/push.php` (a test checks this).

## Teacher notifications

Teachers are told about everything that concerns them, in the app, live over Ably and as a push. All of these go through `App\Services\Notification\TeacherNotifier`, which writes the texts and sends them as `App\Notifications\Teacher\TeacherNotification`: the same `{type, title, body, route?, ...ids}` as students get.

Rules:

- **Only after commit, and never in the way**, like student notifications. A problem is logged as `Teacher notification not sent`.
- **Only active teachers of the branch.** Joining, leaving, being transferred, deactivated or activated is told whatever the teacher's status is.
- **Which school.** A teacher can work in several branches. Every notification carries `school_branch_id`, and the text ends with the branch's name for teachers who work in more than one.
- **Only what changed for them.** When a class, exam or resit timetable is replaced, `TeacherDuties` compares each teacher's lessons or papers before and after, and only teachers whose own part changed are told, including those who have nothing left.
- **One message for several courses.** Courses assigned together, or by one import, are listed in one notification.
- **Email** only for a request for preferred teaching times, a specialty preference added by the school, and subscriptions, as before.

| When | Type | Who | Opens |
|---|---|---|---|
| Courses assigned (one, several, by import, or by changing a course's teacher) | `course_assigned` | the teacher | Courses |
| Courses taken away (removed, or given to another teacher) | `course_removed` | the teacher who had them | Courses |
| Course deactivated / active again | `course_deactivated` / `course_activated` | its teachers | Courses |
| Added to / removed from a specialty | `specialty_assigned` / `specialty_removed` | the teacher | Courses |
| Class timetable activated | `timetable_available` | teachers with lessons in it | Schedule |
| Class timetable replaced, a lesson deleted, or a joint course moved | `timetable_updated` | teachers whose lessons changed | Schedule |
| Exam timetable activated / changed | `exam_timetable_published` / `exam_timetable_updated` | invigilators and teachers of its courses | the exam timetable |
| Resit timetable activated / changed | `resit_timetable_published` / `resit_timetable_updated` | the same, for resits | the resit timetable |
| Semester created, school uses preferred times | `availability_request` | the specialty's teachers | Preferred teaching times |
| Semester created, school does not | `new_semester_available` | the specialty's teachers | Semester |
| Semester dates changed | `semester_updated` | the specialty's teachers and those with lessons | Semester |
| Added to / removed from / transferred between branches | `branch_joined` / `branch_left` / `branch_transferred` | the teacher | Settings |
| Account deactivated / activated in a branch | `account_deactivated` / `account_activated` | the teacher | Settings |
| Announcement published | `announcement` | its teacher recipients | Notifications |
| School event published / deleted before it took place | `school_events` / `school_event_cancelled` | its teacher invitees | the event / Notifications |
| Elections | as for students | participants | Notifications |
| Subscription activated / ending soon | `subscription_activated` / `subscription_renewal_reminder` | the teacher | Settings |

Not sent: exam results (the teacher app has no results screen), and being listed as a possible invigilator (teachers are told once the timetable gives them papers).

## Published at a time

Results, announcements and events can be published now or scheduled. The scheduler runs `notifications:send-due` every minute (`DueStudentNotifications`): it announces each item whose `published_at` has come, once, by setting `exam_result_publications.notified_at`, `resit_result_publications.notified_at`, or `notification_sent_at` on announcements and events. Results published "now" are announced straight away by the same code. Only items published in the last 48 hours are considered, so older items are never announced after a deploy.

Resits are not announced when a mark is entered: that would reveal results early. Students learn how many courses they resit from the results notification.

## Reliability

| Concern | How it is handled |
|---|---|
| No duplicate pushes | One `push_deliveries` row per (notification, device), unique. A job sends to a device only after atomically claiming its row (`pending` → `sending`). A sent row is never sent again, even when the job retries, the sweeper requeues it, or the notification also lists `fcm` |
| Temporary FCM failures (5xx, timeouts, quota) | The row goes back to `pending` and the job throws, so the queue retries it (5 tries, backoff 10s/30s/90s/300s). Only outstanding devices are retried |
| Invalid tokens (`UNREGISTERED`, malformed, `SENDER_ID_MISMATCH`) | The device row is deleted at once; the delivery is marked `invalid_token` |
| Permanent errors (bad credentials, rejected message) | Marked `failed` with the FCM error code, and logged. Credential errors don't count against the device |
| Worker dies mid-send | A `sending` claim older than 5 minutes can be claimed again |
| Push lost between saving the row and queuing the job | `notifications:push-sweep` runs every 5 minutes. It finds in-app rows from the last 2 hours that have no `push_deliveries` rows and whose recipient has a device, and queues them. This is the outbox |
| Retries exhausted | `failed()` marks what is still outstanding as `failed` / `RETRIES_EXHAUSTED` and logs a warning |
| Ordering and priority | Push jobs run on the `push` queue; the worker runs `--queue=push,default`, so pushes go out before bulk work |
| Old records | `push_deliveries` rows older than 30 days are pruned daily (`model:prune`) |

Delivery records are for monitoring. For example, failures by code over the last day:

```sql
SELECT status, error_code, COUNT(*) FROM push_deliveries
WHERE created_at > NOW() - INTERVAL 1 DAY GROUP BY status, error_code;
```

Failed queue jobs are in `failed_jobs` (`php artisan queue:failed`). Push problems are also logged as `Push notifications are misconfigured…` (errors) and `Push notification failed after retries.` (warnings), which Sentry picks up.

## Preferences

Only push can be switched off; the in-app list and Ably always get everything. The first rule that applies wins:

1. The user turned push off altogether → off.
2. The user chose for this category → that choice.
3. The user turned push on altogether → on.
4. The school branch setting `notification.push_enabled` ("Notification Settings", default on).

User choices are stored in `notification_preferences` (only choices that differ from the default).

## Security

- Every notification, device and preference endpoint works on the **signed-in user only**. Another user's notification returns 404.
- The routes for all three user types sit behind `auth:sanctum` + `IdentifyTenant`. The school-admin notification routes used to have no auth middleware.
- The device registered stores the user's `school_branch_id`.
- Device tokens are never returned by the API (`$hidden`).
- `POST …/notifications/test` sends only to yourself and is rate limited.
- **Ably tokens** (`GET v1/auth/ably-token`) can now only subscribe, and only to the channels `routes/channels.php` authorises for that user:
  - their `App.Models.{Type}.{id}` channel;
  - their own `schoolBranch.{branch}.{role}.{id}.*` channels;
  - their branch's recent election results.

  They used to have publish and subscribe on `*`, so any signed-in user could read any user's notifications in any school.
- The Firebase service account is read from `FIREBASE_CREDENTIALS` in memory only. It is never written to disk, logged, or put in an error or API response.

## API

Every route below exists under each prefix: `api/v1/student`, `api/v1/teacher` and `api/v1/school-admin`.

| Method and path | Body / query | Returns |
|---|---|---|
| `GET notifications` | | `{unread: [...], read: [...]}` (existing shape) |
| `GET notifications/feed` | `?status=all\|unread\|read&per_page=1..100&page=` | `{notifications, unread_count, pagination}` |
| `GET notifications/unread-count` | | `{unread}` |
| `POST notification/{id}/read` | | `{id, read_at}` |
| `POST notification/read` (also `notifications/read`) | | Marks all read, returns `{updated}` |
| `DELETE notification/{id}` | | `{id}` |
| `DELETE notifications` | | `{deleted}` |
| `POST notifications/test` | | 202; sends a test on every channel to yourself |
| `GET notification-preferences` | | `{push_enabled, branch_default, categories: [{category, enabled}]}` |
| `PUT notification-preferences` | `{push_enabled?: bool, categories?: {exams: false, …}}` | Same as GET |
| `GET devices` | | Your devices, without tokens |
| `POST devices` | `{token, provider:"fcm", platform:"android\|ios", device_id, device_name, device_model, os_version, app_version, app_build}` | Registers or refreshes a device |
| `POST devices/unregister` | `{token}` or `{device_id}` | `{removed}`; call before signing out |

`POST devices` behaviour:

- Registering a token another user had moves it to you (a shared phone).
- Registering a new token with the same `device_id` replaces the old token (an FCM token refresh).
- The older fields `device_token` and `platform: "andriod"` are still accepted.

To connect the student app, use one line in its push adapter (see its `docs/PUSH_NOTIFICATIONS.md`):

```js
setPushTokenSyncAdapter({
  register: (registration) => authAxios.post("student/devices", registration),
  unregister: (registration) => authAxios.post("student/devices/unregister", registration),
});
```

## Configuration

`config/push.php`, set from Infisical (see [secrets.md](secrets.md#notifications-ably-and-push)):

| Variable | Purpose |
|---|---|
| `FCM_ENABLED` | Master switch for push |
| `FCM_PROJECT_ID` | `smartschoolsuite-60e0b`; checked against the service account |
| `FIREBASE_CREDENTIALS` | The whole service-account JSON (or base64 of it; a file path locally) |
| `PUSH_QUEUE` | Default `push` |
| `BROADCAST_CONNECTION`, `ABLY_KEY` | Ably |

The service account needs permission to send FCM messages: the *Firebase Cloud Messaging API Admin* role, or the default `firebase-adminsdk` account. The **Firebase Cloud Messaging API (V1)** must be enabled in the Google Cloud project.

## Deploying

1. In Infisical, check that `FCM_ENABLED`, `FCM_PROJECT_ID` and `FIREBASE_CREDENTIALS` exist in `staging` and `prod`, and that `BROADCAST_CONNECTION=ably` and `ABLY_KEY` are set.
2. Deploy as usual. Then:
   - the migrations add the `user_devices` columns and the `push_deliveries` and `notification_preferences` tables;
   - the seeders add the "Notification Settings" category and the `notification.push_enabled` branch setting, and `SyncSchoolBranchSettingSeeder` gives every branch the default, on.
3. The new image's queue worker listens on `push,default`, and the scheduler runs `notifications:push-sweep` every 5 minutes and `notifications:send-due` every minute. A migration adds `notified_at` to the two result publication tables.

## Checking push in production: `php artisan push:diagnose`

Run it on the server (`docker compose exec <app container> php artisan push:diagnose`). It checks each step a push needs, in order, and says what to fix:

1. `FCM_ENABLED` is true. While it is false nothing is ever queued, and phones only get notifications while the app is open, over Ably.
2. `FIREBASE_CREDENTIALS` parses as a service account. Only its project and e-mail domain are printed, never the key.
3. `FCM_PROJECT_ID` matches the account, and the account is from the apps' project, `smartschoolsuite-60e0b`.
4. FCM accepts the credentials. This is a validate-only request to a made-up token, so nothing is sent.
5. Jobs on the `push` queue are being taken by a worker, and no push job has failed for good.
6. How many student and teacher devices are registered.
7. What FCM answered for the last 7 days of pushes, by status and error code.

To look at one person, add `--student=<id, e-mail or matricule>` or `--teacher=<id or e-mail>`. It lists their devices (token shortened to its last 6 characters), app version, last use and recent deliveries. Add `--send` to push a test straight to FCM, bypassing the queue, and print FCM's answer for each device.

## Testing push on staging

1. Install a development or ad hoc build of the student app that registers its token (connect the adapter shown above), and sign in on a real device. iOS simulators don't receive pushes.
2. Check the device was registered: `GET api/v1/student/devices` should list it.
3. Background or close the app, then `POST api/v1/student/notifications/test` with the student's token. Within seconds:
   - the phone shows "Test notification";
   - `GET api/v1/student/notifications/feed` lists it;
   - `push_deliveries` has a `sent` row with the same `notification_id`.
4. If nothing arrives, check `push_deliveries.error_code`:

   | Code | Meaning |
   |---|---|
   | `CONFIGURATION` | `FIREBASE_CREDENTIALS` is missing, unreadable, or for another project |
   | `SENDER_ID_MISMATCH` | The token is from another Firebase project than the credentials. For every device at once, the credentials are wrong; the device is kept, and dropped only after `max_device_failures` |
   | `THIRD_PARTY_AUTH_ERROR` | On iOS, the APNs key is missing in Firebase |
   | `PERMISSION_DENIED` / `AUTHENTICATION_ERROR` | The service account lacks the role, or the FCM API is disabled |
   | `UNREGISTERED` | The app was uninstalled or its token is stale; the device row was removed |

   If there is no row at all, check that the queue worker is running and listening on `push`, and look in `failed_jobs`.
5. For preferences: `PUT notification-preferences {"categories":{"account":false}}`, send a test again, and the row is `skipped` / `PREFERENCE`. The test notification is in the `account` category.

## Tests

`php artisan test tests/Feature/Notification tests/Unit/Push`. Firebase and Ably are never called: `Tests\Concerns\FakePushGateway` replaces FCM, and the gateway tests mock the SDK client.
