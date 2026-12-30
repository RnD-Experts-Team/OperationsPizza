<?php

use Illuminate\Support\Facades\Schedule;

// Safety net for the transactional outbox: PublishOutboxEventJob is the primary
// path, this sweeps up anything the queue lost or never published.
Schedule::command('outbox:publish-pending')->everyFiveMinutes()->withoutOverlapping();

// Humanity has no webhooks and no `updated_at` on shifts, so polling a rolling
// window is the ONLY way to notice an edit made in Humanity's own UI. This is
// the primary sync mechanism, not a backstop.
//
// Gated by an explicit opt-in flag, OFF by default: the first pass against a
// store imports its live schedule and can soft-delete local rows, so the cron
// is enabled only after manual `--dry-run` diffs have been read clean (see
// the rollout runbook). --force skips the interactive confirm; the store
// allowlist still scopes which stores a pass may touch.
Schedule::command('humanity:reconcile --force')
    ->hourly()
    ->withoutOverlapping()
    ->skip(fn () => !config('humanity.reconcile.cron_enabled'));

// Read-only: links local employees to Humanity records by TCP id (eid /
// username prefix). This is how humanity_employee_id appears now that nothing
// of ours writes Humanity's employee records — TCP's connector owns them.
// Backstop only, and now the third line of defence: SyncEmployeeToHumanityJob
// fires shortly after a TCP id arrives, and ShiftWriteService retries the same
// lookup the moment a shift-write hits an unlinked employee. This still catches
// anyone both of those missed.
Schedule::command('humanity:sync-employees')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->skip(fn () => config('humanity.driver') !== 'http');

// Shifts a Humanity throttle left owed. Runs often because each shift carries
// its OWN next-attempt time (min(+6h, next midnight)) — this sweep only picks
// up what is actually due, and no-ops during a cooldown. Ordered by shift date
// across all stores, so a throttled publish day drains everyone's Monday
// before anyone's Tuesday.
Schedule::command('humanity:sync-pending-shifts')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->skip(fn () => config('humanity.driver') !== 'http');

// Approved leave is a scheduling guard, so it needs to be fresher than daily.
Schedule::command('humanity:sync-leave')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->skip(fn () => config('humanity.driver') !== 'http');

/*
 | Catalog sync: keeps the positions and job codes we match against in step
 | with Humanity and TCP, so a position or job code someone adds there is
 | picked up without anyone remembering to run a command.
 |
 | These used to be manual-only, on the grounds that catalogs change a few
 | times a year. In practice the gap showed up as shifts failing with
 | POSITION_NOT_MAPPED for people whose position nobody had mapped yet, so
 | they now run on their own. Both are cheap: Humanity's locations/positions
 | are its only resources with a real delta filter (2 calls a run), and the
 | TCP catalog is ~3 calls a day against the 2500/day quota.
 |
 | The auto-map after the Humanity sync is local only (no Humanity calls). It
 | maps every roster label it can match, never overwrites a hand-made mapping,
 | and never touches a store's default; anything ambiguous makes it exit
 | non-zero so the failure shows in the scheduler log. HumanityPositionResolver
 | also maps a label the first time a shift needs it, so this mostly keeps
 | `humanity:map-position --list` honest and surfaces the gaps.
 */
// --full on purpose: locations and positions are single un-paged calls, so a
// full read costs the same 2 calls as the delta, and it does not depend on
// a cursor that can step over a position (Assistant Manager and Crew Leader
// were missing from a store until someone ran --full by hand). A full run
// also retires positions Humanity no longer returns.
Schedule::command('humanity:sync-catalog --full')
    ->hourlyAt(15)
    ->withoutOverlapping()
    ->skip(fn () => config('humanity.driver') !== 'http');

Schedule::command('humanity:map-position --auto-map')
    ->hourlyAt(20)
    ->withoutOverlapping();

Schedule::command('tcp:sync-catalog')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->skip(fn () => config('tcp.driver') !== 'http');

// TCP Manager+ worked hours -> actual_shifts. Incremental via TCP's updatedOn
// delta filter, so each run costs a handful of calls rather than re-reading the
// fortnight.
//
// Every ten minutes, not hourly: TCP is the system of record for worked time
// and the dashboard now writes to it, so a change made in TCP's own UI should
// come back in minutes rather than being up to an hour stale.
//
// The budget maths, since the daily quota is 2500 for the WHOLE service:
//   144 runs/day x ~1 call = ~150/day floor, roughly 6% of the 2250 left after
//   the interactive reserve. Getting there took two fixes — dropping the
//   per-run ping, and bucketing the calculationchanges cache key so all 38
//   stores in a run share ONE feed call instead of one per cursor-minute.
//   Segment fetches sit on top, also shared by every store in the run: one
//   call per 20 people whose time card changed.
//
// Before shortening this further, run `php artisan tcp:quota` against
// production and look at what is actually being spent — the variable part
// depends on punch distribution, not on arithmetic.
Schedule::command('tcp:sync-worksegments')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->skip(fn () => config('tcp.driver') !== 'http');

// Tells a store's Store Managers about an employee still on the clock after
// their shift: 30 minutes past the planned end, or 10 hours after punching in
// when there is no plan. Once per punch. Reads what the sync above stored, so
// it costs no TCP calls; five minutes is finer than that data's ten.
Schedule::command('clock:notify-not-clocked-out')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->skip(fn () => config('tcp.driver') !== 'http');

/*
 | The nightly truth pass, and the backstop for two things the delta above
 | structurally cannot do.
 |
 | A segment VOIDED in TCP simply stops being returned, which a delta cannot
 | tell apart from "unchanged" — so without this, an orphan row is paid out
 | forever. And the delta skips a store whenever /calculationchanges does not
 | name any of its people; TCP does not document whether that feed reflects raw
 | punch inserts or only its own recalculations, so re-reading the window
 | unconditionally is what bounds that risk to a day rather than leaving it open.
 |
 | It also reports who is missing. The delta filters on employeeIds, so TCP only
 | returns people we already knew to ask about; somebody working at a store with
 | no local link is invisible to it by construction.
 |
 | Cost: roughly 76-150 calls, plus one per store for the roster — comfortably
 | inside the ~2250/day left after the interactive reserve. Run at 03:00 in the
 | stores' time, not the app's UTC (which is 10 PM, mid-shift): after the
 | overnight close and before anyone opens.
 */
Schedule::command('tcp:reconcile-worksegments')
    ->dailyAt('03:00')
    ->timezone(config('operations.default_timezone'))
    ->withoutOverlapping()
    ->skip(fn () => config('tcp.driver') !== 'http');
