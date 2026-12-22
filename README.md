# OperationsPizza

The operations backend. Owns **scheduling**, and is the third Laravel service in
the NATS mesh alongside `pizzasys` (auth) and `HiringPizza` (employees).

---

## How it fits together

```
pizzasys ──auth.v1.{user,store}.*──┐
                                   ├──► OperationsPizza ──► Humanity (shifts)
HiringPizza ─hiring.v1.employee.*──┘         │        └───► TCP Manager+ (clocking)
       ▲                                     │
       └────operations.v1.employee.tcp_sync_requested

employees:  HiringPizza ──► TCP Manager+ ──(TCP connector, ~5 min)──► Humanity
```

- **pizzasys** is the auth source of truth. Every request's bearer token is
  verified against it by `AuthTokenStoreScopeMiddleware`; nothing authenticates
  locally, which is why `users` has no password column.
- **HiringPizza** is the employee source of truth and the only writer of staff
  into **TCP**; TCP's own connector carries them into Humanity. Nobody of ours
  writes Humanity's employee records. When scheduling meets an employee with no
  external link, this service asks over NATS and waits — two writers to one
  external system is how duplicate people get created. Humanity employee ids
  are then discovered read-only by `humanity:sync-employees`, matching
  Humanity's `eid`/username prefix against `employees.tcp_employee_id`.
- **Humanity** is the source of truth for **published** shifts. Managers build
  the week here: every create, edit and delete is a local `draft`, and nothing
  reaches Humanity until the week is published (`POST published-schedules`),
  which snapshots it and pushes each draft as a `publish_week` bulk operation.
  Once pushed, the reconciler follows Humanity again; it leaves drafts alone.
- **TCP Manager+** is the source of truth for worked hours (clocking). Neither
  vendor has a sandbox — see "Safety model" below.

## Key decisions worth knowing before you change anything

| Thing | Why it is the way it is |
|---|---|
| Humanity is only called **by a publish** (shifts), and never inside a DB transaction | Building a week costs no Humanity calls and employees never see a half-built one. The push (`PendingShiftSyncService::publishOne`) makes Humanity match each row, staffing included, and records the Humanity id as soon as a create succeeds, so a retry updates instead of duplicating. |
| **Actual** shifts write through to **TCP**, the same way planned shifts write through to Humanity | Worked time is payroll data and TCP owns it, so a manager amending yesterday's hours on the dashboard has to reach TCP or it is not real. A local-only edit was silently reverted an hour later by `tcp:sync-worksegments`, which read TCP's unchanged value back over the top of it. Same ordering as shifts: guard → write TCP → mirror what TCP returned (it applies rounding we do not model). A failure rejects the request; no orphan row claims hours payroll cannot see. |
| An actual shift is a **roll-up over segments**, not one row per punch | Punching out and back in CLOSES a segment in TCP and OPENS another, so one shift routinely arrives as several. `actual_shifts` used to be 1:1 with a segment while `shift_assignment_id` was unique and overlap-matching mapped every segment of a split shift onto the same assignment — so the second segment could not be written at all. The raw punches now live in `tcp_work_segments`; `ActualShiftRollup` groups them by a gap threshold (`tcp.rollup.gap_minutes`, 60) into the shift a manager reviews. Anything wider is a genuine split shift, not a break. |
| An actual shift has **derived** and **asserted** fields, and they never mix | DERIVED: `time_variance` (matches/differs/unplanned) and `needs_attention`, recomputed freely by anything including the sync. ASSERTED: `review_state` (unreviewed/worked/absent) and `grouping_pinned`, set only by a person and never touched by a background job. The old single `status` column conflated a comparison, a structural fact and a human verdict, which is why an edit could silently turn a no-show into "worked as planned". `needs_attention` is what lets `review_state` stay pure — a clean shift raises nothing, so nobody clicks through it. The pre-split `status` string is no longer emitted; read the axes. |
| **TCP owns every time; we own everything TCP has no word for** | Times, durations and punches are recomputed from TCP on every pass and are never locally overridden. What is ours: the GROUPING (which segments form a shift — TCP stores segments and has no notion of a shift over them), the link to the planned assignment, the human verdict, the label and the manager's note. None of those can contradict TCP, which is why a manager may merge or split shifts and have it stick. A change to one of them spends no TCP call. |
| An **absence** stays local | It is the absence of worked time, and TCP has no segment for it — marking one DELETES the segments instead, because leaving them would keep paying someone who never turned up. |
| A **call-off** keeps the person on the shift | `POST shift-assignments/{id}/call-off` sets the assignment `released` and records the absence with its reason (`absence_reasons`, one list for every store, retired never deleted) and `called_off_at`; notice is derived, never stored. A cover (`POST …/cover`) is a NEW assignment with `covers_assignment_id`, so the call-off survives the shift being covered, and undo (`DELETE …/call-off`) is refused once a cover exists. A person with punches for the shift cannot be called off. Released assignments count for nothing (hours, cost, conflicts, Humanity staffing). On a published week both reach Humanity at once (a throttle leaves the shift `pending` for the retry sweep); otherwise they are local drafts like any edit. Every absence route (`absent`, `absent-actual`, `call-off`) requires an active `absence_reason_id`. |
| "On the clock" is an **open segment**, not a separate table | A segment with `time_out` NULL is somebody clocked in right now, so the board is one indexed query and costs no TCP call. There used to be an `employee_clock_states` table, which only `TcpClockService` ever wrote to — meaning a punch made at a physical clock or in TCP's own app never reached it, and `clock-status` could be wrong for fifteen minutes. The sync now persists open segments, so it is right wherever the punch was made. |
| A shift in progress has **no end time** | `is_open` is set and `end_time`/`ends_at_utc` stay NULL; `duration_minutes` is minutes worked so far. Filling in "now" would make a running shift look finished, with an end that crept forward. Past `tcp.rollup.max_shift_hours` it stops accruing and raises `needs_attention` — it never invents an end, because only a real punch or a correction in TCP can close a segment. |
| Accepting a clock-in **links**, never re-enters | The punch is the evidence — it carries the employee's real punch times and TCP's missed-punch flags. Attaching it to a planned shift only sets `shift_assignment_id`. Rewriting it as a manager-entered segment would destroy exactly the record a payroll dispute needs. |
| Humanity is called **inside** the transaction (employees, in HiringPizza) | The opposite trade-off, chosen deliberately: a failed push must roll the employee back, and the payload can only be built after the child rows are written. |
| Shifts store **both** wall-clock and UTC | Wall clock is what we display and what Humanity speaks; UTC is what every query, sort and overlap check uses. Comparing `TIME` columns breaks the moment a shift crosses midnight — and the store closes at 00:00, so that is routine. |
| `duration_minutes` is the true UTC delta | On the two DST days a year it differs from the clock-face duration. It is the payroll-facing number, so nothing should recompute hours from the wall-clock strings. |
| The week starts **Tuesday** | `store_schedule_settings.week_start_dow`, not a constant. Shifts store an absolute date; `day_index` is computed per request and never persisted (the sole exception is `schedule_template_shifts`, which is week-relative by nature). |
| The scheduling timezone comes from **Humanity**, not from `stores` | `StoreTimezoneResolver` reads it off the mapped Humanity location. Humanity has no per-request timezone and interprets every date and `HH:MM` we send in its location's local time, so a second local copy could only ever drift from the value that actually decides what a shift means. Falls back to `OPERATIONS_DEFAULT_TIMEZONE` for an unmapped store. |
| `users` and `stores` hold **identity only** | No `is_active`, no roles, no verification state. pizzasys owns all of that and is consulted on every request, so a mirrored copy would go stale and disagree. The local rows exist so `created_by_user_id` can name a human and so shifts can be store-scoped. |
| Bulk work is always async, **one day per run** | Copy week, templates and clear week only write drafts now, but a publish is still ~70 Humanity calls against an undocumented, account-wide rate limit. Each run processes a single day then re-queues itself, so with 38 stores publishing at once every store gains Monday before any store gains Tuesday. A throttle then costs everyone their last days instead of costing late stores their whole week. |
| Bulk work never rolls back | Deleting shifts we already created to "undo" is worse than a partial week, especially once employees have seen it. Failures surface per item with Retry Failed. |

## The Humanity API, in one screen

Three different Humanity API surfaces exist. **Use v2 REST**
(`https://www.humanity.com/api/v2`). Do not mix in the legacy v1 RPC API or
`api.humanity.com/v1` (which the official PHP SDK targets). `docs.humanity.org`
is a different company entirely.

- **Auth is the `password` grant** — there is no `client_credentials`. It
  authenticates *as a real user*, and that user's **role is the entire
  permission model** (v2 returns `scope: null`). `POST`/`DELETE /shifts` need
  Manager (2) or Supervisor (3), so the service account must be one of those.
- **Errors live in the body, not the HTTP status.** v2 documents only 200 and
  400, and the SDK sends `suppress_response_codes=1`. `status: 1` is success,
  `91` is throttled, `7`/`20` are permission failures. Anything trusting
  `$response->successful()` treats a throttle as success.
- **`schedule` means Position ID.** The container a shift belongs to is the
  Position; there is no separate schedule object. It is what our UI calls a
  "department".
- **No webhooks.** Polling is the only option, which is why the reconciler is
  the primary sync mechanism rather than a backstop.
- **Assignment is `PUT /shifts/{id}`** with `add`/`remove` CSV lists — there is
  no `/shifts/{id}/employees` sub-resource — and a `PUT` **silently does nothing**
  without the matching `update_*` flag.
- **Rate limits are real but unpublished.** Status 91 fires reliably on bulk
  shift creation. There is no documented number, window or reset — the question
  has sat unanswered on Humanity's own developer forum for years — and it
  appears to be account-wide, so every store shares one budget. Treated as
  something to survive rather than predict: `HumanityRateLimiter` paces and
  pauses every call through one shared gate, a throttle during a publish hands
  the shift to `humanity:sync-pending-shifts` (`pending`), and each 91 is
  logged with the trailing call counts plus the response headers and body,
  because that is the only way this service will ever learn where the real
  ceiling sits.

## Setup

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
```

### Prerequisites that are not code

These must exist or the service does nothing useful:

1. **NATS streams and durable consumers.** The app never calls `create()` — see
   the comment in `JetStreamConsumer::getOrInitConsumer`. Someone must run:
   ```bash
   nats stream add OPERATIONS_EVENTS --subjects 'operations.v1.>'
   nats consumer add AUTH_EVENTS   OPERATIONS_AUTH_CONSUMER   --filter 'auth.v1.>'   --pull
   nats consumer add HIRING_EVENTS OPERATIONS_HIRING_CONSUMER --filter 'hiring.v1.>' --pull
   ```
   Plus the `*_TESTING_*` variants when `DEV_MODE=1`.

   Create a *new* durable with `--deliver=all`. Stores, users and the employee
   roster reach this service only as replayed events — there is no store API and
   no importer — and the default `new` policy leaves the database empty without
   ever reporting an error. `event_inbox` makes the replay idempotent.
2. **Registration in pizzasys.** One seeder does the permissions, the
   `service_clients` row and the `auth_rules` in one idempotent pass:
   ```bash
   php artisan db:seed --class=OperationsServiceSeeder   # in pizzasys
   ```
   It prints the raw token ONCE — that value is `AUTH_SERVER_CALL_TOKEN`. Only
   its sha256 is stored, so re-run with `OPERATIONS_ROTATE_TOKEN=1` to reissue.

   The service identity is **`Operations`**, and that one string has to be
   identical in three places or every request 403s: `service_clients.name`,
   `auth_rules.service`, and our `AUTH_SERVER_SERVICE_NAME`. (Do not confuse it
   with `operations-system`, which is the unrelated `source` label on the events
   we publish and the `service` field of the health payload.)
3. **The employee roster.** Employees hired before HiringPizza's outbox existed
   have no `employee.created` event for the replay to find. Manufacture them
   from HiringPizza:
   ```bash
   php artisan hiring:republish-employees --dry-run   # in HiringPizza
   php artisan hiring:republish-employees
   ```
4. **A Humanity app** (Settings → API v2) and a **Manager/Supervisor service
   account**. There is no Humanity sandbox — these are live-account credentials.
5. **Store ↔ Humanity mappings.** Nothing is matched by name at runtime, so
   until these rows exist every shift write fails with a 422:
   ```bash
   php artisan humanity:sync-catalog                        # fetch the catalog
   php artisan humanity:map-location --list                 # see both sides
   php artisan humanity:map-location  --store=<store_number>  # STORE_NOT_MAPPED
   php artisan humanity:map-position  --store=<store_number> --default
   ```
   Both commands are interactive when run without flags, and refuse ids that
   Humanity doesn't actually have.
6. **Store ↔ TCP bindings.** TCP Locations are *named by store_number*
   ("03795-00001") — a convention, and `tcp:sync-catalog` is where it is
   enforced. It also mirrors TCP's job-code catalog (per-store codes like
   "Crew Member - 3795-01", attributed by their "Restaurant Id" custom field),
   which is what clock-ins resolve their `jobCodeId` from:
   ```bash
   php artisan tcp:sync-catalog          # bind locations, mirror job codes
   php artisan tcp:sync-catalog --check  # report only, write nothing
   ```
   Exits non-zero while any store lacks a matching TCP location, so gate on it.

### Running

```bash
php artisan serve
php artisan queue:work --queue=humanity,default   # bulk ops live on the humanity queue
php artisan nats:consume                          # long-running
php artisan schedule:work
```

## Commands

| Command | What it does |
|---|---|
| `nats:consume` | Long-running JetStream consumer (auth + hiring events). |
| `outbox:publish-pending` | Sweeper for the transactional outbox. Scheduled every 5 min. |
| `humanity:sync-catalog` | Pulls Humanity locations + positions into the mapping tables. `--auto-map` matches stores by name. Scheduled hourly with `--full` (2 calls: both lists are un-paged, so full costs the same as a delta). |
| `humanity:map-location` | Binds a store to a Humanity location. **Required** — store numbers never match Humanity's location names, so nothing is inferred at runtime. `--list` shows both sides. |
| `humanity:map-position` | Maps a position to a Humanity position for a store. `--auto-map` (scheduled hourly, local only) maps every roster label it can match by name, preferring the position named for the store; a label with a variant suffix (`TCP_POSITION_VARIANT_SUFFIXES`, same variable as HiringPizza, default `AT,Management Trainee`) falls back to its base ("Crew Member - AT" -> "Crew Member"). The shift writer also maps a label the first time it needs one. Without a match and without a `--default` row, the shift create fails `POSITION_NOT_MAPPED`. |
| `humanity:reconcile` | Reconciles our shift mirror against Humanity. **Always `--dry-run` first and read the per-shift diff it prints.** Non-dry-run asks for confirmation (`--force` for cron). |
| `humanity:sync-leave` | Mirrors Humanity leave into `time_off`. `--dry-run` supported. |
| `humanity:sync-employees` | READ-ONLY: links local employees to Humanity records by TCP id (`eid` / username prefix). This is how `humanity_employee_id` gets populated. |
| `tcp:sync-catalog` | Binds stores to TCP locations by name and mirrors the job-code catalog. `--check` for report-only. Scheduled daily at 04:00 (~3 TCP calls). |
| `tcp:sync-worksegments` | TCP worked hours → `tcp_work_segments` → rolled up into `actual_shifts`. Delta-driven. `--dry-run` supported. |
| `tcp:reconcile-worksegments` | Nightly truth pass. Re-reads the window ignoring the cursor and the changes gate, retires segments TCP no longer has, and reports people TCP says work here that we have no link for. `--dry-run`, `--days`, `--store`. |
| `tcp:inspect-employees` | Read-only: TCP roster vs our links, coverage report. |
| `tcp:quota` | What the 2500/day TCP quota is being spent on. |

## Staffing history (`GET /v1/stores/{storeId}/schedule/insights`)

What the schedule builder shows a manager next to hourly sales: how many people
were **actually on the clock** each hour, per weekday, over a window of business
weeks. The sales half is `GET /api/reports/scheduling-insights/{store}` in
LC_PIZZA_DATA; the dashboard merges the two.

| Query | Notes |
|---|---|
| `start_date`, `end_date` | `YYYY-MM-DD`, both or neither. Without them: the four complete business weeks before the week containing today (store timezone, store week start). |

- **Source:** `tcp_work_segments` (what TCP recorded), never the plan. Open segments
  (someone on the clock now) are skipped; a segment is capped at
  `tcp.rollup.max_shift_hours`. The plan is returned beside it as
  `scheduled_headcount` (only `assigned` people, not open or released slots).
- **Hours** are store-local. The first hour of a business day is worked out from the
  store's own hours (the middle of the time it is closed, e.g. closed 00:00-09:00 gives
  05:00; 05:00 if it is never closed), and time before it belongs to the **previous
  business date**, the same rule the sales table uses, so the two line up hour for hour.
- **Days that count:** a business date with no worked time at all is skipped and does
  not count towards that weekday's average (`skipped_dates`). On a date that counts,
  an hour nobody worked is a real 0.
- **Odd weeks are flagged, not hidden, and nothing is configured.** Each week's value is
  compared with the median of the *other* weeks and is a `spike` or `dip` when it is far
  off compared with how much those weeks normally move (a steady hour flags on a small
  change, a jumpy one needs a big one) and big compared with the store's own busiest
  hour, so small absolute differences never flag. If most weeks would flag, the hour is
  `volatile` instead. Every figure carries `avg` (all weeks) and `typical` (flagged weeks
  left out), and `anomalies` lists the flagged ones.
- **Per hour:** `headcount` (avg people on the clock, with low/high), `scheduled_headcount`,
  `by_job` (average people per job label, e.g. how much of the hour had a Manager).
  **Per day:** `labor_hours`, `labor_cost` (worked hours x `employees.hourly_rate`, falling
  back to the store default rate), `employees_worked`.
- Cached per store and window for 10 minutes. Covered by the existing pizzasys rule
  `GET /v1/stores/{storeId}/**` (`view schedule` / `manage schedule`).

Code: `Services/Scheduling/StaffingHistoryService`, `Support/HourlyCoverage` (hour
bucketing, DST-safe), `Support/OutlierDetector`.

## Safety model (both vendors are production-only)

### What the worked-hours delta cannot do on its own

`tcp:sync-worksegments` is a delta, and two things are structurally invisible to
one. `tcp:reconcile-worksegments` exists for both, and is why it is scheduled
nightly rather than offered as a repair tool.

- **Deletions.** A segment voided in TCP simply stops being returned, which is
  indistinguishable from "unchanged". Without a sweep, an orphan row is paid out
  forever.
- **The changes gate.** The delta skips a store when `/calculationchanges` names
  none of its people. TCP does not document whether that feed reflects raw punch
  inserts or only its own recalculations — the published spec says only
  "employee time card changes" — so treating it as a gate risks dropping a
  punch. Re-reading the window unconditionally bounds that risk to a day.
- **Who is missing.** The delta filters on `employeeIds`, so TCP only returns
  people we already knew to ask about. `GET /worksegments` has **no** location
  filter (confirmed against TCP's OpenAPI spec: fifteen query parameters, none
  of them location), so the store's own roster has to come from
  `GET /employees?locations=` — one extra call per store, affordable nightly and
  emphatically not on a ten-minute loop.

Neither Humanity nor TCP has a sandbox — credentials always mean the live
account. Four layers stand between a dev box and real data:

1. **`*_DRIVER=fake`** (default): in-memory doubles, no credentials needed.
   The fakes enforce the same write gates, so tests exercise them.
2. **`*_WRITES_ENABLED=false`** (default): every mutating call throws.
3. **`EXTERNAL_WRITE_ALLOWED_STORES`**: the rollout allowlist. While set,
   shift writes, bulk jobs, clock punches, reconciler imports and worksegment
   mirroring all skip or refuse stores not on the list. Pilot against the
   dedicated test store, widen store by store, unset at full rollout.
4. **The reconciler is triple-gated**: cron runs only when
   `HUMANITY_RECONCILE_CRON=true` (default false); a manual non-dry-run
   requires interactive confirmation or `--force`; and `--dry-run` prints the
   actual per-shift diff (imports, field-level updates, deletes) so the first
   pass against a store is approved on evidence, not counts.

(The old `HUMANITY_ENV`/`TCP_ENV` labels are gone — with no sandbox to point
at, "sandbox" only ever mislabeled the live account, and it inverted safety by
enabling the cron reconciler and skipping the confirm prompt.)

## Testing

```bash
php artisan test
```

Runs on in-memory SQLite against `FakeHumanityClient`, so no credentials and no
network are needed. `QUEUE_CONNECTION=null` deliberately: `PublishOutboxEventJob`
does real NATS I/O, and a `sync` queue would make every write test dial a broker.

Arm failures on the fake to prove the rollback paths:

```php
app(FakeHumanityClient::class)->failNext('createShift');
app(FakeHumanityClient::class)->throttleNext('createShift');  // status 91
```
