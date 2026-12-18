<?php

use App\Http\Controllers\Api\ReportDatasetController;
use App\Http\Controllers\Api\V1\AbsenceReasonController;
use App\Http\Controllers\Api\V1\ActualShiftController;
use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\ClockController;
use App\Http\Controllers\Api\V1\EmployeeAbsenceController;
use App\Http\Controllers\Api\V1\EmployeeSkillController;
use App\Http\Controllers\Api\V1\EmployeeSyncController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\PerfectDayFeedController;
use App\Http\Controllers\Api\V1\PublishedScheduleController;
use App\Http\Controllers\Api\V1\ScheduleBulkController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\ScheduleTemplateController;
use App\Http\Controllers\Api\V1\ShiftAssignmentController;
use App\Http\Controllers\Api\V1\ShiftController;
use App\Http\Controllers\Api\V1\ShiftPresetController;
use App\Http\Controllers\Api\V1\SkillController;
use App\Http\Controllers\Api\V1\TimeOffController;
use App\Reports\ReportDatasets;
use Illuminate\Support\Facades\Route;

/*
| Every route is verified against pizzasys by AuthTokenStoreScopeMiddleware,
| and all but health and the skills routes are store-scoped. {storeId} is the
| store_number STRING ("03759-00001"), matching HiringPizza — not the numeric
| pk NATS events use.
|
| Updates are POST, not PUT/PATCH: the house convention across these services.
| Bulk endpoints return 202 + a batch id; they fan out into dozens of Humanity
| calls against an undocumented rate limit and cannot be synchronous.
|
| Rate limits (AppServiceProvider): `throttle:api` covers every route, ahead of
| the pizzasys call. Routes that build the whole grid, fan out to Humanity or
| punch TCP add their own tier on top. Poll routes REPLACE it with `api-poll`
| instead, since the general read limit is lower and would cap them.
*/

Route::prefix('v1')->middleware(['throttle:api', 'auth.token.store'])->group(function (): void {
    Route::get('health', [HealthController::class, 'show'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll')->name('api.v1.health');

    // ---- the skills list (shared by every store; edited by the head) -------
    Route::get('skills', [SkillController::class, 'index'])->name('api.v1.skills.index');
    Route::post('skills', [SkillController::class, 'store'])->name('api.v1.skills.store');
    Route::post('skills/{skillId}', [SkillController::class, 'update'])->whereNumber('skillId')->name('api.v1.skills.update');
    Route::delete('skills/{skillId}', [SkillController::class, 'destroy'])->whereNumber('skillId')->name('api.v1.skills.destroy');

    // ---- the absence reasons list (shared by every store; edited by the head) --
    // Read with ?stores=<store number> so pizzasys can check the store; see the
    // Operations auth-rule seeder.
    Route::get('absence-reasons', [AbsenceReasonController::class, 'index'])->name('api.v1.absence-reasons.index');
    Route::post('absence-reasons', [AbsenceReasonController::class, 'store'])->name('api.v1.absence-reasons.store');
    Route::post('absence-reasons/{reasonId}', [AbsenceReasonController::class, 'update'])->whereNumber('reasonId')->name('api.v1.absence-reasons.update');

    // Employees of several stores (?storeIds[]=…) against every skill. Store-less
    // like hiring's all-stores employee list; pizzasys checks each store asked for.
    Route::get('skills/overview', [EmployeeSkillController::class, 'overview'])->name('api.v1.employee-skills.overview');
    // Unified calendar feed. Stores are in the query (stores=a,b), not the path:
    // the pizzasys rule must read store_id_sources.query ["stores"] with policy "all".
    Route::get('calendar/feed', \App\Http\Controllers\Api\V1\CalendarFeedController::class)->name('api.v1.calendar.feed');

    Route::prefix('stores/{storeId}')->group(function (): void {
        // ---- the one call that boots the whole grid -------------------------
        Route::get('schedule/week', [ScheduleController::class, 'week'])->middleware('throttle:api-heavy')->name('api.v1.schedule.week');
        Route::get('schedule/employees', [ScheduleController::class, 'employees'])->name('api.v1.schedule.employees');
        Route::get('schedule/departments', [ScheduleController::class, 'departments'])->name('api.v1.schedule.departments');
        Route::get('schedule/insights', [ScheduleController::class, 'insights'])->middleware('throttle:api-heavy')->name('api.v1.schedule.insights');

        // ---- planned shifts (write-through to Humanity) ---------------------
        Route::post('shifts', [ShiftController::class, 'store'])->name('api.v1.shifts.store');
        Route::get('shifts/{shiftId}', [ShiftController::class, 'show'])->whereNumber('shiftId')->name('api.v1.shifts.show');
        Route::post('shifts/{shiftId}', [ShiftController::class, 'update'])->whereNumber('shiftId')->name('api.v1.shifts.update');
        Route::delete('shifts/{shiftId}', [ShiftController::class, 'destroy'])->whereNumber('shiftId')->name('api.v1.shifts.destroy');

        // ---- actual shifts (local only, never pushed to Humanity) -----------
        Route::post('actual-shifts', [ActualShiftController::class, 'store'])->name('api.v1.actual-shifts.store');
        Route::post('actual-shifts/{actualId}', [ActualShiftController::class, 'update'])->whereNumber('actualId')->name('api.v1.actual-shifts.update');
        Route::post('actual-shifts/{actualId}/absent', [ActualShiftController::class, 'absent'])->whereNumber('actualId')->name('api.v1.actual-shifts.absent');

        /*
         | Grouping, asserted by a manager.
         |
         | Which punches form one shift is decided by a gap threshold, and a
         | threshold is a default rather than a verdict. These two let a person
         | overrule it, and the decision is pinned so the next sync leaves it
         | alone.
         |
         | Neither touches TCP. Grouping is ours — TCP stores segments and has no
         | concept of a shift over them — so there is nothing to tell it, and the
         | hours are unchanged either way: the same punches, counted once.
         */
        Route::post('actual-shifts/{actualId}/merge', [ActualShiftController::class, 'merge'])->whereNumber('actualId')->name('api.v1.actual-shifts.merge');
        Route::post('actual-shifts/{actualId}/split', [ActualShiftController::class, 'split'])->whereNumber('actualId')->name('api.v1.actual-shifts.split');
        Route::delete('actual-shifts/{actualId}', [ActualShiftController::class, 'destroy'])->whereNumber('actualId')->name('api.v1.actual-shifts.destroy');
        Route::post('shift-assignments/{assignmentId}/confirm-actual', [ActualShiftController::class, 'confirmPlanned'])
            ->whereNumber('assignmentId')->name('api.v1.actual-shifts.confirm');
        // The mirror of confirm-actual: "they never turned up". Addresses the
        // ASSIGNMENT, so a planned shift with no actual yet can be marked in
        // one call — the client used to create a "worked as planned" entry and
        // then flip it, which momentarily recorded the opposite of the truth.
        Route::post('shift-assignments/{assignmentId}/absent-actual', [ActualShiftController::class, 'absentPlanned'])
            ->whereNumber('assignmentId')->name('api.v1.actual-shifts.absent-planned');

        /*
         | One employee's place on a shift (the assignment id is the grid card's
         | id). A call-off keeps the person on the shift as `released`, with the
         | absence and its reason; a cover is a new assignment pointing back at
         | it. Both reach Humanity at once on a published week.
         */
        Route::post('shift-assignments/{assignmentId}/call-off', [ShiftAssignmentController::class, 'callOff'])
            ->whereNumber('assignmentId')->name('api.v1.shift-assignments.call-off');
        Route::delete('shift-assignments/{assignmentId}/call-off', [ShiftAssignmentController::class, 'undoCallOff'])
            ->whereNumber('assignmentId')->name('api.v1.shift-assignments.undo-call-off');
        Route::post('shift-assignments/{assignmentId}/cover', [ShiftAssignmentController::class, 'cover'])
            ->whereNumber('assignmentId')->name('api.v1.shift-assignments.cover');

        // ---- availability & time off ----------------------------------------
        Route::get('availability', [AvailabilityController::class, 'index'])->name('api.v1.availability.index');
        Route::post('availability-overrides', [AvailabilityController::class, 'store'])->name('api.v1.availability.store');
        // Accepts a raw numeric id or the "override-{id}-{dayIndex}" display id
        // the week grid hands back verbatim from the availability projection.
        Route::delete('availability-overrides/{overrideId}', [AvailabilityController::class, 'destroy'])
            ->where('overrideId', '\d+|override-\d+-\d+')->name('api.v1.availability.destroy');

        Route::get('time-off', [TimeOffController::class, 'index'])->name('api.v1.time-off.index');
        Route::post('time-off', [TimeOffController::class, 'store'])->name('api.v1.time-off.store');
        Route::delete('time-off/{timeOffId}', [TimeOffController::class, 'destroy'])->whereNumber('timeOffId')->name('api.v1.time-off.destroy');

        // ---- templates -------------------------------------------------------
        Route::get('schedule-templates', [ScheduleTemplateController::class, 'index'])->name('api.v1.templates.index');
        Route::post('schedule-templates', [ScheduleTemplateController::class, 'store'])->name('api.v1.templates.store');
        Route::get('schedule-templates/{templateId}', [ScheduleTemplateController::class, 'show'])->whereNumber('templateId')->name('api.v1.templates.show');
        Route::post('schedule-templates/{templateId}', [ScheduleTemplateController::class, 'update'])->whereNumber('templateId')->name('api.v1.templates.update');
        Route::delete('schedule-templates/{templateId}', [ScheduleTemplateController::class, 'destroy'])->whereNumber('templateId')->name('api.v1.templates.destroy');

        // ---- shift presets (a store's own saved shift times) -----------------
        Route::get('shift-presets', [ShiftPresetController::class, 'index'])->name('api.v1.shift-presets.index');
        Route::post('shift-presets', [ShiftPresetController::class, 'store'])->name('api.v1.shift-presets.store');
        Route::delete('shift-presets/{presetId}', [ShiftPresetController::class, 'destroy'])->whereNumber('presetId')->name('api.v1.shift-presets.destroy');

        // ---- published weeks (multipart screenshot upload) --------------------
        Route::get('published-schedules', [PublishedScheduleController::class, 'index'])->name('api.v1.published.index');
        Route::post('published-schedules', [PublishedScheduleController::class, 'store'])->name('api.v1.published.store');
        Route::get('published-schedules/{publishedId}', [PublishedScheduleController::class, 'show'])->whereNumber('publishedId')->name('api.v1.published.show');
        Route::delete('published-schedules/{publishedId}', [PublishedScheduleController::class, 'destroy'])->whereNumber('publishedId')->name('api.v1.published.destroy');

        // ---- bulk (always async: 202 + batch id) -----------------------------
        Route::post('schedule/bulk/create-shifts', [ScheduleBulkController::class, 'createShifts'])->middleware('throttle:external-fanout')->name('api.v1.bulk.create-shifts');
        Route::post('schedule/bulk/copy-week', [ScheduleBulkController::class, 'copyWeek'])->middleware('throttle:external-fanout')->name('api.v1.bulk.copy-week');
        Route::post('schedule/bulk/apply-template', [ScheduleBulkController::class, 'applyTemplate'])->middleware('throttle:external-fanout')->name('api.v1.bulk.apply-template');
        Route::post('schedule/bulk/clear-week', [ScheduleBulkController::class, 'clearWeek'])->middleware('throttle:external-fanout')->name('api.v1.bulk.clear-week');
        Route::get('schedule/bulk/{batchId}', [ScheduleBulkController::class, 'show'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll')->name('api.v1.bulk.show');
        Route::post('schedule/bulk/{batchId}/retry-failed', [ScheduleBulkController::class, 'retryFailed'])->middleware('throttle:external-fanout')->name('api.v1.bulk.retry');

        // ---- clocking (TCP Manager+, NOT Humanity) ---------------------------
        // Worked time lives in TCP; shifts live in Humanity. Kept apart on
        // purpose — nothing here touches the `shifts` tables.
        Route::post('employees/{employeeId}/clock-in', [ClockController::class, 'clockIn'])->whereNumber('employeeId')->middleware('throttle:clocking')->name('api.v1.clock.in');
        Route::post('employees/{employeeId}/clock-out', [ClockController::class, 'clockOut'])->whereNumber('employeeId')->middleware('throttle:clocking')->name('api.v1.clock.out');
        Route::get('employees/{employeeId}/clock-status', [ClockController::class, 'status'])->whereNumber('employeeId')->withoutMiddleware('throttle:api')->middleware('throttle:api-poll')->name('api.v1.clock.status');

        // Everyone on the clock at this store, in one query. No TCP call, so a
        // dashboard may poll it — which was not true of clock-status, where each
        // miss cost a vendor request per employee.
        Route::get('on-the-clock', [ClockController::class, 'onTheClock'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll')->name('api.v1.clock.on-the-clock');

        /*
         | Break punches, registered only when tcp.breaks_enabled is on — and it
         | is off by default.
         |
         | A shift here is continuous expected work: you work it, or you are
         | asked to leave. Breaks are not something the business schedules, so
         | offering the action implied a concept that does not exist. The code
         | behind these is kept rather than deleted, because a store or a state
         | may yet mandate a meal break.
         |
         | This hides only the ACTION. The sync still handles a shift arriving as
         | several segments, because anyone can punch out and back in at a
         | physical clock and TCP will split it regardless of what we offer.
         */
        if (config('tcp.breaks_enabled')) {
            Route::post('employees/{employeeId}/break-start', [ClockController::class, 'breakStart'])->whereNumber('employeeId')->middleware('throttle:clocking')->name('api.v1.clock.break-start');
            Route::post('employees/{employeeId}/break-end', [ClockController::class, 'breakEnd'])->whereNumber('employeeId')->middleware('throttle:clocking')->name('api.v1.clock.break-end');
        }

        // ---- an employee's absences at this store (the profile's notes tab) --
        Route::get('employees/{employeeId}/absences', [EmployeeAbsenceController::class, 'index'])->whereNumber('employeeId')->name('api.v1.employee-absences.index');

        // ---- employee skills (one rating per employee, seen from any store) --
        Route::get('employees/{employeeId}/skills', [EmployeeSkillController::class, 'index'])->whereNumber('employeeId')->name('api.v1.employee-skills.index');
        Route::post('employees/{employeeId}/skills/{skillId}', [EmployeeSkillController::class, 'upsert'])
            ->whereNumber('employeeId')->whereNumber('skillId')->name('api.v1.employee-skills.upsert');
        Route::delete('employees/{employeeId}/skills/{skillId}', [EmployeeSkillController::class, 'destroy'])
            ->whereNumber('employeeId')->whereNumber('skillId')->name('api.v1.employee-skills.destroy');

        // ---- the unsynced-employee loop ---------------------------------------
        Route::get('employees/{employeeId}/sync-status', [EmployeeSyncController::class, 'status'])->whereNumber('employeeId')->withoutMiddleware('throttle:api')->middleware('throttle:api-poll')->name('api.v1.employees.sync-status');
        Route::post('employees/{employeeId}/humanity-sync', [EmployeeSyncController::class, 'request'])->whereNumber('employeeId')->middleware('throttle:external-fanout')->name('api.v1.employees.humanity-sync');
    });
});

// The skill ratings as CSV for Excel: ?start_date=&end_date=[&stores=a,b], no stores =
// every store. A shared secret (X-Secret-Key), not a user token, so it has no pizzasys
// auth rule. The general `api` limit applies, keyed on the IP (there is no bearer token).
Route::get('v1/skills/export/csv', [EmployeeSkillController::class, 'export'])
    ->name('api.v1.employee-skills.export')->middleware(['throttle:api', 'auth.secret.key']);

// The Data service's Perfect Day task generator, polling every minute with a shared
// secret (X-Secret-Key), so no pizzasys rule. Plain JSON, no row caps.
Route::get('v1/perfect-day/shifts', [PerfectDayFeedController::class, 'shifts'])
    ->name('api.v1.perfect-day.shifts')->middleware(['throttle:service-secret', 'auth.secret.key']);
Route::post('v1/perfect-day/absences/import', [PerfectDayFeedController::class, 'importAbsences'])
    ->name('api.v1.perfect-day.absences.import')->middleware(['throttle:service-secret', 'auth.secret.key']);
Route::get('v1/perfect-day/clock-outs', [PerfectDayFeedController::class, 'clockOuts'])
    ->name('api.v1.perfect-day.clock-outs')->middleware(['throttle:service-secret', 'auth.secret.key']);

/*
| The report dataset contract, the same in every service. It lives at the API
| root, outside v1, and is verified by the same middleware: the catalog is open
| to any signed-in user, and each dataset has its own literal query route (never
| a {key} parameter) so pizzasys can hold one rule per dataset. The body's
| `stores` are store codes; an empty list is a global check only.
*/
Route::get('report-datasets', [ReportDatasetController::class, 'catalog'])->name('api.report-datasets.catalog')->middleware(['throttle:api', 'auth.token.store']);
foreach (ReportDatasets::DATASETS as $dataset) {
    Route::post('report-datasets/'.$dataset::KEY.'/query', [ReportDatasetController::class, 'query'])->defaults('dataset', $dataset::KEY)->name('api.report-datasets.query.'.$dataset::KEY)->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
}
