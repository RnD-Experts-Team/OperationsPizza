<?php

namespace App\Services\Scheduling;

use App\Models\ActualShift;
use App\Models\PublishedSchedule;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpWorkSegment;
use App\Services\External\ExternalWriteGuard;
use App\Services\Humanity\Exceptions\HumanityRateLimitException;
use App\Services\Humanity\HumanityClientInterface;
use App\Services\Humanity\PendingShiftSyncService;
use App\Services\Scheduling\Exceptions\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Calling off a scheduled shift, undoing it, and covering it.
 *
 * A call-off never removes the person: their assignment becomes `released` and
 * carries an absence (reason, and when they told us), so it stays true that they
 * called off even after somebody else takes the shift. A cover is a NEW
 * assignment on the same shift that points back at the one it covers.
 *
 * Humanity: these happen on the day, so on a PUBLISHED week the change goes to
 * Humanity at once instead of waiting for the next publish. As everywhere, the
 * vendor is written first and a real failure rejects the request with nothing
 * saved; a throttle is the exception — it is saved here and the shift is handed
 * to the retry sweep (`pending`), exactly like a publish. On a week that has not
 * been published it is a local edit like any other: the shift goes back to
 * `draft` and the next publish carries it.
 */
class CallOffService
{
    public function __construct(
        private readonly ExternalWriteGuard $writeGuard,
        private readonly HumanityClientInterface $humanity,
        private readonly PendingShiftSyncService $pendingSync,
        private readonly ShiftFingerprint $fingerprint,
        private readonly ShiftWriteService $shiftWriter,
        private readonly ActualShiftService $actuals,
        private readonly ShiftQueryService $query,
        private readonly WeekResolver $weeks,
    ) {
    }

    /**
     * @return ActualShift the absence
     */
    public function callOff(
        Store $store,
        ShiftAssignment $assignment,
        int $absenceReasonId,
        ?string $note = null,
        ?\DateTimeInterface $calledOffAt = null,
        ?int $userId = null,
    ): ActualShift {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        if ($assignment->status !== ShiftAssignment::STATUS_ASSIGNED) {
            throw new SchedulingException('This shift has already been called off.', 'ALREADY_CALLED_OFF', 409);
        }

        $shift = $assignment->shift;
        $this->assertNoPunches($assignment, $shift);

        $live = $this->isLiveInHumanity($store, $shift, $assignment);
        $throttled = $live && $this->pushStaffing($shift, fn () => $this->humanity->unassignEmployees(
            (string) $shift->humanity_shift_id,
            [(string) $assignment->humanity_employee_id]
        ));

        $actual = DB::transaction(function () use ($store, $assignment, $absenceReasonId, $note, $calledOffAt, $userId) {
            $assignment->update(['status' => ShiftAssignment::STATUS_RELEASED]);

            return $this->actuals->markAbsent(
                $store,
                $assignment,
                $absenceReasonId,
                $note,
                $userId,
                $calledOffAt ?? CarbonImmutable::now(),
            );
        });

        $this->settleSync($store, $shift->fresh(), $live, $throttled);

        return $actual;
    }

    /** Take a call-off back, as a mistake: the person works the shift again. */
    public function undoCallOff(Store $store, ShiftAssignment $assignment): void
    {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        if ($assignment->status !== ShiftAssignment::STATUS_RELEASED) {
            throw new SchedulingException('This shift has not been called off.', 'NOT_CALLED_OFF', 409);
        }

        if ($this->coverOf($assignment) !== null) {
            throw new SchedulingException(
                'Somebody is covering this shift, so the call-off can no longer be undone.',
                'COVER_EXISTS',
                409
            );
        }

        $shift = $assignment->shift;

        $live = $this->isLiveInHumanity($store, $shift, $assignment);
        $throttled = $live && $this->pushStaffing($shift, fn () => $this->humanity->assignEmployees(
            (string) $shift->humanity_shift_id,
            [(string) $assignment->humanity_employee_id],
            true
        ));

        DB::transaction(function () use ($assignment) {
            $assignment->update(['status' => ShiftAssignment::STATUS_ASSIGNED]);

            $actual = $assignment->actualShift()->withCount('segments')->first();

            if ($actual === null || $actual->review_state !== ActualShift::REVIEW_ABSENT) {
                return;
            }

            // A row that exists only to carry the absence goes with it. One a
            // punch has since landed on (the TCP sync attaches those without
            // asking) is kept, back to waiting for review.
            if ($actual->segments_count === 0) {
                $actual->forceDelete();

                return;
            }

            $actual->forceFill([
                'review_state' => ActualShift::REVIEW_UNREVIEWED,
                'absence_reason_id' => null,
                'called_off_at' => null,
            ])->save();
        });

        $this->settleSync($store, $shift->fresh(), $live, $throttled);
    }

    /**
     * Put somebody on a called-off assignment's shift.
     *
     * @return ShiftAssignment the new assignment
     */
    public function cover(Store $store, ShiftAssignment $assignment, int $employeeId, bool $force = false, ?Request $request = null): ShiftAssignment
    {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        if ($assignment->status !== ShiftAssignment::STATUS_RELEASED) {
            throw new SchedulingException('Only a called-off shift can be covered.', 'NOT_CALLED_OFF', 409);
        }

        if ($this->coverOf($assignment) !== null) {
            throw new SchedulingException('This shift is already covered.', 'ALREADY_COVERED', 409);
        }

        if ($employeeId === (int) $assignment->employee_id) {
            throw new SchedulingException('The person who called off cannot cover their own shift.', 'COVER_IS_CALLER', 422);
        }

        $shift = $assignment->shift;

        [$employee, $humanityEmployeeId] = $this->shiftWriter->prepareAssignee($store, $shift, $employeeId, $force, $request);

        $live = $this->isLiveInHumanity($store, $shift, null);
        $throttled = $live && $this->pushStaffing($shift, fn () => $this->humanity->assignEmployees(
            (string) $shift->humanity_shift_id,
            [$humanityEmployeeId],
            true
        ));

        $cover = DB::transaction(function () use ($shift, $employee, $humanityEmployeeId, $assignment) {
            $attributes = [
                'humanity_employee_id' => $humanityEmployeeId,
                'status' => ShiftAssignment::STATUS_ASSIGNED,
                'covers_assignment_id' => $assignment->id,
            ];

            // The pair is unique on the shift even for a removed row, so someone
            // who was taken off this shift earlier is put back, not duplicated.
            $existing = $shift->assignments()->withTrashed()->where('employee_id', $employee->id)->first();

            if ($existing === null) {
                return $shift->assignments()->create($attributes + ['employee_id' => $employee->id]);
            }

            $existing->restore();
            $existing->update($attributes);

            return $existing;
        });

        $this->settleSync($store, $shift->fresh(), $live, $throttled);

        return $cover;
    }

    /**
     * The assignment an old debrief was about: that employee's still-working
     * assignment on a shift at this store on that store-local date, on a shift
     * that is published now or was published before (so never a draft that
     * Humanity has not had). First by start time if there are several.
     */
    public function assignmentForImport(Store $store, int $employeeId, string $date): ?ShiftAssignment
    {
        return ShiftAssignment::query()
            ->with('shift')
            ->join('shifts', 'shifts.id', '=', 'shift_assignments.shift_id')
            ->where('shift_assignments.employee_id', $employeeId)
            ->where('shift_assignments.status', ShiftAssignment::STATUS_ASSIGNED)
            ->whereNull('shifts.deleted_at')
            ->where('shifts.store_id', $store->id)
            ->whereDate('shifts.shift_date', $date)
            ->where(fn ($query) => $query
                ->where('shifts.sync_status', '!=', Shift::SYNC_DRAFT)
                ->orWhereNotNull('shifts.humanity_shift_id'))
            ->orderBy('shifts.starts_at_utc')
            ->orderBy('shift_assignments.id')
            ->select('shift_assignments.*')
            ->get()
            // One that was already marked absent is not this debrief's to take.
            ->first(fn (ShiftAssignment $assignment) => !ActualShift::query()
                ->where('shift_assignment_id', $assignment->id)
                ->where('review_state', ActualShift::REVIEW_ABSENT)
                ->exists());
    }

    /**
     * Record an old debrief as an absence on a past shift: exactly what a
     * call-off records, but HISTORY. Nothing goes to Humanity and the shift's
     * sync state is left alone, because the week is long over and employees
     * are not looking at it.
     *
     * Null when the employee has punches for the shift (they worked it, so it
     * is not an absence); the caller reports that as no match.
     */
    public function recordImported(
        Store $store,
        ShiftAssignment $assignment,
        int $absenceReasonId,
        ?string $note,
        ?\DateTimeInterface $calledOffAt,
        int $debriefId,
    ): ?ActualShift {
        try {
            $this->assertNoPunches($assignment, $assignment->shift);
        } catch (SchedulingException) {
            return null;
        }

        return DB::transaction(function () use ($store, $assignment, $absenceReasonId, $note, $calledOffAt, $debriefId) {
            $assignment->update(['status' => ShiftAssignment::STATUS_RELEASED]);

            return $this->actuals->markAbsent($store, $assignment, $absenceReasonId, $note, null, $calledOffAt, $debriefId);
        });
    }

    /** One assignment as the grid draws it. */
    public function present(Store $store, ShiftAssignment $assignment): array
    {
        $assignment = ShiftAssignment::query()
            ->with(['shift', 'employee', 'actualShift.absenceReason'])
            ->find($assignment->id);

        $weekStart = $this->weekStartFor($store, $assignment->shift);

        return $this->query->toDtos(collect([$assignment]), $weekStart)[0] ?? [];
    }

    // ----------------------------------------------------------------- helpers

    /** The active assignment covering this one, if any. */
    private function coverOf(ShiftAssignment $assignment): ?ShiftAssignment
    {
        return ShiftAssignment::query()
            ->where('covers_assignment_id', $assignment->id)
            ->first();
    }

    /**
     * A call-off is "they did not work it". If a punch is already there for the
     * shift, that is somebody who left early, which is a different thing and is
     * reviewed as worked time.
     */
    private function assertNoPunches(ShiftAssignment $assignment, Shift $shift): void
    {
        $hasPunches = TcpWorkSegment::query()
            ->where('employee_id', $assignment->employee_id)
            ->overlapping($shift->starts_at_utc, $shift->ends_at_utc)
            ->exists()
            || ActualShift::query()
                ->where('shift_assignment_id', $assignment->id)
                ->whereHas('segments')
                ->exists();

        if ($hasPunches) {
            throw new SchedulingException(
                'This employee already has punches for this shift, so it cannot be recorded as a call-off.',
                'HAS_PUNCHES',
                409
            );
        }
    }

    /**
     * Whether the change has to reach Humanity now: the week is published and
     * Humanity already has this shift (and, for an existing assignment, the
     * person on it).
     */
    private function isLiveInHumanity(Store $store, Shift $shift, ?ShiftAssignment $assignment): bool
    {
        if ($shift->humanity_shift_id === null) {
            return false;
        }

        if ($assignment !== null && $assignment->humanity_employee_id === null) {
            return false;
        }

        return PublishedSchedule::query()
            ->where('store_id', $store->id)
            ->whereDate('week_start_date', $this->weekStartFor($store, $shift)->toDateString())
            ->whereNull('unpublished_at')
            ->exists();
    }

    /**
     * Run the Humanity call. Returns true when a throttle stopped it, which the
     * caller turns into `pending` after saving; anything else propagates and
     * nothing is saved.
     */
    private function pushStaffing(Shift $shift, callable $call): bool
    {
        try {
            $call();
        } catch (HumanityRateLimitException $e) {
            // Only a shift Humanity holds as we last wrote it is handed to the
            // retry sweep. A draft still has unpublished edits, which must wait
            // for the publish; the sweep would send them early.
            if ($shift->sync_status === Shift::SYNC_SYNCED) {
                $this->pendingSync->markPending($shift, $e);
            }

            return true;
        }

        return false;
    }

    /**
     * Leave the shift in the state its week implies once the staffing changed.
     *
     * Not live (week not published, or Humanity has not got the shift): it is a
     * local edit, so a shift Humanity already holds goes back to `draft` for the
     * next publish. Live and sent: Humanity now matches, so the stored hash is
     * brought up to date or the reconciler would read our own write as an edit
     * made in Humanity.
     */
    private function settleSync(Store $store, Shift $shift, bool $live, bool $throttled): void
    {
        if ($throttled) {
            return;
        }

        if (!$live) {
            if ($shift->sync_status === Shift::SYNC_SYNCED && $shift->humanity_shift_id !== null) {
                $shift->forceFill(['sync_status' => Shift::SYNC_DRAFT])->save();
            }

            return;
        }

        if ($shift->sync_status !== Shift::SYNC_SYNCED) {
            return;
        }

        $ids = $shift->assignments()
            ->where('status', ShiftAssignment::STATUS_ASSIGNED)
            ->whereNotNull('humanity_employee_id')
            ->pluck('humanity_employee_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $shift->forceFill(['humanity_hash' => $this->fingerprint->forLocalShift($shift, $ids)])->save();
    }

    private function weekStartFor(Store $store, Shift $shift): CarbonImmutable
    {
        return $this->weeks->weekStartFor(
            CarbonImmutable::parse($shift->shift_date),
            $this->weeks->weekStartDow($store->settings())
        );
    }
}
