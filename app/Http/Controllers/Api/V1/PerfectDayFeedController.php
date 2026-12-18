<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AbsenceReason;
use App\Models\ActualShift;
use App\Models\Shift;
use App\Models\Store;
use App\Services\Scheduling\CallOffService;
use App\Services\Scheduling\Exceptions\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * What the Data service's Perfect Day task generator reads, every minute, with
 * the shared secret: who is scheduled when, and who has just clocked out.
 *
 * Plain rows, no caps. Everything is compared on the UTC columns, never the
 * store's wall clock.
 */
class PerfectDayFeedController extends Controller
{
    /**
     * Every shift that is published now or was published before, overlapping
     * [from, to): one row per assignment, called-off ones included.
     *
     * "Was published before" is `humanity_shift_id`: only a publish (or the
     * reconciler importing from Humanity) ever sets it, so a draft that has one
     * is a published shift edited since, and one without it was never published
     * and stays out. Such a row carries `has_unpublished_changes` and shows the
     * times and staff AS THEY ARE NOW, not as published: the publish snapshot is
     * not a reliable source (it predates call-offs and covers, and shifts that
     * were already in Humanity have none), and Humanity's own copy is not stored.
     *
     * A shift deleted since it was published keeps showing, flagged, until the
     * delete reaches Humanity (the next publish), with the staff it had.
     */
    public function shifts(Request $request): JsonResponse
    {
        $input = $this->validated($request, [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
        ]);

        $rows = DB::table('shift_assignments as sa')
            ->join('shifts', 'shifts.id', '=', 'sa.shift_id')
            ->join('stores', 'stores.id', '=', 'shifts.store_id')
            ->join('employees', 'employees.id', '=', 'sa.employee_id')
            ->leftJoin('humanity_positions as hp', 'hp.humanity_position_id', '=', 'shifts.humanity_position_id')
            ->leftJoin('actual_shifts as absence', function ($join) {
                $join->on('absence.shift_assignment_id', '=', 'sa.id')
                    ->whereNull('absence.deleted_at')
                    ->where('absence.review_state', 'absent');
            })
            ->leftJoin('absence_reasons as ar', 'ar.id', '=', 'absence.absence_reason_id')
            ->where(function ($query) {
                // Live: published, or a published shift edited since.
                $query->where(fn ($live) => $live
                    ->whereNull('shifts.deleted_at')
                    ->whereNull('sa.deleted_at')
                    ->where(fn ($published) => $published
                        ->where('shifts.sync_status', '!=', Shift::SYNC_DRAFT)
                        ->orWhereNotNull('shifts.humanity_shift_id')))
                    // Deleted, with Humanity still holding it until the next publish
                    // (a delete removes the shift's assignments with it).
                    ->orWhere(fn ($deleted) => $deleted
                        ->whereNotNull('shifts.deleted_at')
                        ->whereNotNull('shifts.humanity_shift_id')
                        ->where('shifts.sync_status', '!=', Shift::SYNC_SYNCED));
            })
            ->where('shifts.starts_at_utc', '<', $this->utc($input['to']))
            ->where('shifts.ends_at_utc', '>', $this->utc($input['from']))
            ->when($this->stores($request), fn ($query, $stores) => $query->whereIn('stores.store_number', $stores))
            ->orderBy('shifts.starts_at_utc')
            ->orderBy('sa.id')
            ->select([
                'shifts.id as shift_id',
                'sa.id as assignment_id',
                'sa.status as assignment_status',
                'sa.covers_assignment_id',
                'stores.store_number',
                'employees.id as employee_id',
                'employees.first_name',
                'employees.last_name',
                DB::raw('COALESCE(hp.name, employees.position_label) as position'),
                'shifts.starts_at_utc',
                'shifts.ends_at_utc',
                'ar.name as absence_reason',
                DB::raw("CASE WHEN shifts.deleted_at IS NOT NULL OR shifts.sync_status IN ('draft', 'parked') THEN 1 ELSE 0 END as has_unpublished_changes"),
            ]);

        $data = [];

        foreach ($rows->cursor() as $row) {
            $data[] = [
                'shift_id' => (int) $row->shift_id,
                'assignment_id' => (int) $row->assignment_id,
                'assignment_status' => $row->assignment_status,
                'covers_assignment_id' => $row->covers_assignment_id === null ? null : (int) $row->covers_assignment_id,
                'store_number' => $row->store_number,
                'employee_id' => (int) $row->employee_id,
                'employee_name' => $this->name($row),
                'position' => $row->position,
                'starts_at_utc' => $this->iso($row->starts_at_utc),
                'ends_at_utc' => $this->iso($row->ends_at_utc),
                'absence_reason' => $row->absence_reason,
                // Edited, deleted or failed to send since: Humanity has another version.
                'has_unpublished_changes' => (bool) $row->has_unpublished_changes,
            ];
        }

        return response()->json(['data' => $data]);
    }

    /** Segments that ended (time out set) at or after `since`. */
    public function clockOuts(Request $request): JsonResponse
    {
        $input = $this->validated($request, ['since' => ['required', 'date']]);

        $rows = DB::table('tcp_work_segments as seg')
            ->join('stores', 'stores.id', '=', 'seg.store_id')
            ->join('employees', 'employees.id', '=', 'seg.employee_id')
            ->whereNull('seg.deleted_at')
            ->whereNotNull('seg.time_out')
            ->where('seg.ends_at_utc', '>=', $this->utc($input['since']))
            ->when($this->stores($request), fn ($query, $stores) => $query->whereIn('stores.store_number', $stores))
            ->orderBy('seg.ends_at_utc')
            ->orderBy('seg.id')
            ->select([
                'seg.tcp_work_segment_id as segment_id',
                'stores.store_number',
                'employees.id as employee_id',
                'employees.first_name',
                'employees.last_name',
                'seg.starts_at_utc',
                'seg.ends_at_utc',
            ]);

        $data = [];

        foreach ($rows->cursor() as $row) {
            $data[] = [
                'segment_id' => $row->segment_id,
                'store_number' => $row->store_number,
                'employee_id' => (int) $row->employee_id,
                'employee_name' => $this->name($row),
                'starts_at_utc' => $this->iso($row->starts_at_utc),
                'ends_at_utc' => $this->iso($row->ends_at_utc),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Old call-off / no-call-no-show debriefs from the Data service, recorded as
     * absences on the shifts they were about. History, so nothing goes to
     * Humanity. Idempotent on `debrief_id`.
     *
     * A call-off is recorded under "Other" (the old debrief never said why) and a
     * no call no show under "No call no show"; the reasons are found by name.
     */
    public function importAbsences(Request $request, CallOffService $callOffs): JsonResponse
    {
        $input = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:200'],
            'rows.*.debrief_id' => ['required', 'integer', 'min:1'],
            'rows.*.store_number' => ['required', 'string'],
            'rows.*.employee_id' => ['required', 'integer', 'min:1'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.type' => ['required', 'in:call_off,no_call_no_show'],
            'rows.*.note' => ['nullable', 'string', 'max:65000'],
            'rows.*.created_at' => ['required', 'date'],
        ]);

        $reasonNames = ['call_off' => 'Other', 'no_call_no_show' => 'No call no show'];
        $reasons = [];

        foreach (array_unique(array_column($input['rows'], 'type')) as $type) {
            $id = AbsenceReason::query()->where('name', $reasonNames[$type])->value('id');

            // The head may have renamed one. Say so rather than file under a guess.
            abort_if($id === null, 409, "The absence reason \"{$reasonNames[$type]}\" does not exist, so {$type} debriefs cannot be imported.");

            $reasons[$type] = (int) $id;
        }

        $stores = [];
        $results = [];

        foreach ($input['rows'] as $row) {
            $debriefId = (int) $row['debrief_id'];
            $none = ['debrief_id' => $debriefId, 'matched' => false];

            // Done already: say where, create nothing.
            $done = ActualShift::query()->where('imported_debrief_id', $debriefId)->first();

            if ($done !== null) {
                $results[] = ['debrief_id' => $debriefId, 'matched' => true, 'assignment_id' => $done->shift_assignment_id];

                continue;
            }

            $stores[$row['store_number']] ??= Store::query()->where('store_number', $row['store_number'])->first();
            $store = $stores[$row['store_number']];
            $assignment = $store === null ? null : $callOffs->assignmentForImport($store, (int) $row['employee_id'], $row['date']);

            if ($assignment === null) {
                $results[] = $none;

                continue;
            }

            try {
                $actual = $callOffs->recordImported(
                    $store,
                    $assignment,
                    $reasons[$row['type']],
                    $row['note'] ?? null,
                    $row['type'] === 'call_off' ? CarbonImmutable::parse($row['created_at'])->utc() : null,
                    $debriefId,
                );
            } catch (SchedulingException) {
                // E.g. the employee has since left the store.
                $actual = null;
            }

            $results[] = $actual === null
                ? $none
                : ['debrief_id' => $debriefId, 'matched' => true, 'assignment_id' => (int) $assignment->id];
        }

        return response()->json(['results' => $results]);
    }

    /** A machine caller: a failed validation is a plain 422 with the first message. */
    private function validated(Request $request, array $rules): array
    {
        $validator = Validator::make($request->query(), $rules + ['stores' => ['nullable', 'array'], 'stores.*' => ['string']]);
        abort_if($validator->fails(), 422, $validator->errors()->first());

        return $validator->validated();
    }

    /** @return array<int, string>|null null = every store */
    private function stores(Request $request): ?array
    {
        $stores = array_values(array_unique(array_filter(array_map('trim', (array) $request->query('stores', [])))));

        return $stores === [] ? null : $stores;
    }

    /** The UTC columns hold naive UTC, so compare in that form. */
    private function utc(string $instant): string
    {
        return CarbonImmutable::parse($instant, 'UTC')->utc()->toDateTimeString();
    }

    private function iso(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }

    private function name(object $row): string
    {
        return trim("{$row->first_name} {$row->last_name}");
    }
}
