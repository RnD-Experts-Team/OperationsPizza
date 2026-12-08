<?php

namespace App\Services\Scheduling;

use App\Jobs\PublishOutboxEventJob;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Services\Humanity\HumanityEmployeeLinker;
use App\Services\Humanity\HumanityPositionResolver;
use App\Services\OperationsEvents\OperationsEventFactory;
use App\Services\OperationsEvents\OperationsOutboxService;
use App\Services\Scheduling\Dto\ResolvedShiftTime;
use App\Services\Scheduling\Exceptions\EmployeeNotSyncedException;
use App\Services\Scheduling\Exceptions\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The ONLY place a planned shift is written.
 *
 * Every write is LOCAL and leaves the shift `draft`. Nothing reaches Humanity
 * here: the week is pushed when a manager publishes it (PublishedScheduleService
 * queues one `sync` item per draft shift, and PendingShiftSyncService::publishOne
 * makes Humanity match each row). So a manager can build and rework a week
 * freely, and employees only ever see the version that was published.
 *
 * The checks that used to happen on the way to Humanity still happen here, so a
 * draft is always publishable: the employee must be linked to Humanity and the
 * store's position must resolve.
 */
class ShiftWriteService
{
    public function __construct(
        private readonly \App\Services\External\ExternalWriteGuard $writeGuard,
        private readonly HumanityPositionResolver $positions,
        private readonly ShiftTimeResolver $times,
        private readonly StoreTimezoneResolver $timezones,
        private readonly WeekResolver $weeks,
        private readonly ConflictDetector $conflicts,
        private readonly AvailabilityProjector $availability,
        private readonly EmployeeSyncRequestService $syncRequests,
        private readonly HumanityEmployeeLinker $employeeLinker,
        private readonly OperationsEventFactory $events,
        private readonly OperationsOutboxService $outbox,
    ) {
    }

    /**
     * @param  array{employee_id:int, shift_date:string, start_time:string, end_time:string, label?:string,
     *               shift_type?:string, note?:string, position_label?:string, slots?:int, force?:bool}  $data
     */
    public function create(Store $store, array $data, ?Request $request = null): Shift
    {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        $settings = $store->settings();
        $timezone = $this->timezones->for($store);

        $employee = $this->resolveEmployee($store, (int) $data['employee_id']);

        $time = $this->times->resolve(
            $data['shift_date'],
            $data['start_time'],
            $data['end_time'],
            $timezone
        );

        $this->guard($store, $employee, $time, $settings, (bool) ($data['force'] ?? false));

        $locationId = $this->positions->locationId($store);
        $positionId = $this->positions->positionId($store, $employee, $data['position_label'] ?? null);

        $humanityEmployeeId = $this->requireHumanityLink($employee, $store, $request);

        return DB::transaction(function () use ($store, $employee, $time, $data, $locationId, $positionId, $humanityEmployeeId, $request) {
            $shift = Shift::query()->create(array_merge($time->toAttributes(), [
                'store_id' => $store->id,
                'humanity_location_id' => $locationId,
                'humanity_position_id' => $positionId,
                'humanity_shift_id' => null,
                'label' => $data['label'] ?? null,
                'shift_type' => $data['shift_type'] ?? 'custom',
                'note' => $data['note'] ?? null,
                'slots' => (int) ($data['slots'] ?? 1),
                'is_published' => false,
                'origin' => Shift::ORIGIN_OPERATIONS,
                'recurring_group_id' => $data['recurring_group_id'] ?? null,
                'created_by_user_id' => $request?->user()?->id,
                'sync_status' => Shift::SYNC_DRAFT,
            ]));

            $shift->assignments()->create([
                'employee_id' => $employee->id,
                'humanity_employee_id' => $humanityEmployeeId,
                'status' => 'assigned',
            ]);

            $this->recordEvent('operations.v1.shift.created', [
                'shift_id' => $shift->id,
                'humanity_shift_id' => null,
                'store_number' => $store->store_number,
                'employee_id' => $employee->id,
                'shift_date' => $time->shiftDate,
            ], $request);

            return $shift->load('assignments');
        });
    }

    /**
     * Update times/label/note, and optionally move the shift to a different
     * employee. Local only: the shift goes back to `draft`, and the next publish
     * makes Humanity match it, staffing included.
     */
    public function update(Store $store, Shift $shift, array $data, ?Request $request = null): Shift
    {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        $settings = $store->settings();
        $timezone = $this->timezones->for($store);

        // The ACTIVE assignment. A called-off one stays on the shift as
        // `released`, so first() could hand back the person who is not working it.
        $assignment = $shift->assignments()->where('status', ShiftAssignment::STATUS_ASSIGNED)->first();

        if ($assignment === null) {
            throw new SchedulingException('This shift has no assignment to update.', 'SHIFT_UNASSIGNED', 422);
        }

        $employee = array_key_exists('employee_id', $data) && (int) $data['employee_id'] !== (int) $assignment->employee_id
            ? $this->resolveEmployee($store, (int) $data['employee_id'])
            : $this->resolveEmployee($store, (int) $assignment->employee_id);

        $time = $this->times->resolve(
            $data['shift_date'] ?? $shift->shift_date->toDateString(),
            $data['start_time'] ?? $shift->start_time,
            $data['end_time'] ?? $shift->end_time,
            $timezone
        );

        $this->guard($store, $employee, $time, $settings, (bool) ($data['force'] ?? false), $shift->id);

        $positionId = filled($data['position_label'] ?? null)
            ? $this->positions->positionId($store, $employee, (string) $data['position_label'])
            : ($shift->humanity_position_id ?: $this->positions->positionId($store, $employee));

        $humanityEmployeeId = $this->requireHumanityLink($employee, $store, $request);

        return DB::transaction(function () use ($shift, $assignment, $employee, $time, $data, $positionId, $humanityEmployeeId, $store, $request) {
            $shift->update(array_merge($time->toAttributes(), [
                'humanity_position_id' => $positionId,
                'label' => $data['label'] ?? $shift->label,
                'shift_type' => $data['shift_type'] ?? $shift->shift_type,
                'note' => array_key_exists('note', $data) ? $data['note'] : $shift->note,
                'slots' => (int) ($data['slots'] ?? $shift->slots),
                'sync_status' => Shift::SYNC_DRAFT,
                'sync_attempts' => 0,
                'sync_next_attempt_at' => null,
            ]));

            $assignment->update([
                'employee_id' => $employee->id,
                'humanity_employee_id' => $humanityEmployeeId,
            ]);

            $this->recordEvent('operations.v1.shift.updated', [
                'shift_id' => $shift->id,
                'humanity_shift_id' => $shift->humanity_shift_id,
                'store_number' => $store->store_number,
                'employee_id' => $employee->id,
                'shift_date' => $time->shiftDate,
            ], $request);

            return $shift->fresh(['assignments']);
        });
    }

    /**
     * Remove a shift. One Humanity never had is simply gone. One it has stays
     * soft-deleted as `draft`, so the next publish deletes it there too; until
     * then employees still see the published version, which is the point of
     * publishing.
     */
    public function delete(Store $store, Shift $shift, ?Request $request = null): void
    {
        $this->writeGuard->assertAllowed((string) $store->store_number);

        DB::transaction(function () use ($shift, $store, $request) {
            $shift->assignments()->delete();

            $shift->forceFill([
                'sync_status' => $shift->humanity_shift_id === null ? Shift::SYNC_SYNCED : Shift::SYNC_DRAFT,
                'sync_attempts' => 0,
                'sync_next_attempt_at' => null,
            ])->save();

            $shift->delete();

            $this->recordEvent('operations.v1.shift.deleted', [
                'shift_id' => $shift->id,
                'humanity_shift_id' => $shift->humanity_shift_id,
                'store_number' => $store->store_number,
            ], $request);
        });
    }

    /**
     * What a NEW assignment on an existing shift has to pass: the employee
     * belongs to the store, is free (no overlap, availability, time off), and is
     * linked to Humanity. The same checks a shift create makes � used to cover a
     * called-off shift, which adds a person without writing the shift itself.
     *
     * @return array{0: Employee, 1: string} the employee and their Humanity id
     */
    public function prepareAssignee(Store $store, Shift $shift, int $employeeId, bool $force = false, ?Request $request = null): array
    {
        $employee = $this->resolveEmployee($store, $employeeId);

        $time = $this->times->resolve(
            $shift->shift_date->toDateString(),
            $shift->start_time,
            $shift->end_time,
            $this->timezones->for($store)
        );

        $this->guard($store, $employee, $time, $store->settings(), $force);

        return [$employee, $this->requireHumanityLink($employee, $store, $request)];
    }

    // ------------------------------------------------------------------ guards

    private function guard(
        Store $store,
        Employee $employee,
        ResolvedShiftTime $time,
        $settings,
        bool $force,
        ?int $ignoreShiftId = null,
    ): void {
        if ($force) {
            return;
        }

        $conflicts = $this->conflicts->conflictsFor(
            (int) $employee->id,
            $time->startsAtUtc,
            $time->endsAtUtc,
            $ignoreShiftId
        );

        if ($conflicts->isNotEmpty()) {
            throw SchedulingException::conflict($this->conflicts->describe($conflicts));
        }

        // The projector works a week at a time, so ask for the week that
        // actually contains this shift — using the store's configured start
        // day, not PHP's default Monday.
        $weekStart = $this->weeks->weekStartFor(
            CarbonImmutable::parse($time->shiftDate),
            $this->weeks->weekStartDow($settings)
        );

        $rules = $this->availability->forWeek(
            $store,
            collect([$employee->load('availabilityDays.times')]),
            $weekStart,
            $settings
        );

        $blocking = $this->availability->blocking(
            $rules,
            (int) $employee->id,
            $time->shiftDate,
            substr($time->startTime, 0, 5),
            substr($time->endTime, 0, 5)
        );

        if ($blocking !== []) {
            throw SchedulingException::unavailable($blocking);
        }
    }

    private function resolveEmployee(Store $store, int $employeeId): Employee
    {
        $employee = Employee::query()
            ->with(['availabilityDays.times'])
            ->assignedToStore((string) $store->store_number)
            ->find($employeeId);

        if ($employee === null) {
            throw new SchedulingException(
                "Employee {$employeeId} is not assigned to store {$store->store_number}.",
                'EMPLOYEE_NOT_IN_STORE',
                404,
                ['employee_id' => $employeeId]
            );
        }

        return $employee;
    }

    /**
     * The unsynced-employee fork. Nothing is written anywhere except a
     * successful live lookup: we ask HiringPizza over NATS and hand the UI a
     * resumable error so the manager's typed shift survives the wait.
     */
    private function requireHumanityLink(Employee $employee, Store $store, ?Request $request): string
    {
        if ($employee->isLinkedToHumanity()) {
            return (string) $employee->humanity_employee_id;
        }

        if ($employee->isLinkedToTcp()) {
            // One targeted lookup, tried before falling back to the wait loop:
            // it turns "wait for tomorrow's humanity:sync-employees" into
            // "usually resolves on the very next shift save". The same lookup
            // runs proactively from SyncEmployeeToHumanityJob the moment a TCP
            // id arrives, so by now it has often already succeeded.
            $humanityId = $this->employeeLinker->link($employee);

            if ($humanityId !== null) {
                return $humanityId;
            }

            // Already in TCP — waiting on TCP's own connector to carry them
            // into Humanity (~5 min), not on anything HiringPizza needs to do.
            // Firing tcp_sync_requested here would ask for a TCP push that
            // already happened.
            throw EmployeeNotSyncedException::awaitingTcpConnector($employee, (string) $store->store_number);
        }

        $syncRequest = $this->syncRequests->request(
            $employee,
            (string) $store->store_number,
            $request?->user()?->id,
            $request
        );

        Log::info('Scheduling hit an employee with no Humanity link; sync requested', [
            'employee_id' => $employee->id,
            'store_number' => $store->store_number,
            'attempts' => $syncRequest->attempts,
        ]);

        throw new EmployeeNotSyncedException($employee, $syncRequest, (string) $store->store_number);
    }

    private function recordEvent(string $subject, array $data, ?Request $request): void
    {
        $envelope = $this->events->make($subject, $data, $request);
        $row = $this->outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }

}
