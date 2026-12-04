<?php

namespace App\Services\Scheduling;

use App\Jobs\ProcessBulkOperationJob;
use App\Models\ScheduleBulkOperation;
use App\Models\ScheduleTemplate;
use App\Models\Shift;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One UI action ("copy previous week") becomes ~70 Humanity calls, and Humanity
 * throttles on exactly that pattern. So bulk work is queued, reported per item,
 * and never rolled back — deleting shifts we already created to "undo" is worse
 * than a partial week, especially once employees have seen it.
 */
class BulkOperationService
{
    public function __construct(
        private readonly WeekResolver $weeks,
        private readonly ShiftQueryService $shifts,
        private readonly ScheduleTemplateService $templates,
    ) {
    }

    public function copyWeek(Store $store, string $sourceWeek, string $targetWeek, string $mode, ?int $userId): ScheduleBulkOperation
    {
        $settings = $store->settings();
        $dow = $this->weeks->weekStartDow($settings);

        $source = $this->weeks->normalizeWeekStart($sourceWeek, $dow);
        $target = $this->weeks->normalizeWeekStart($targetWeek, $dow);

        $assignments = $this->shifts->assignmentsForRange(
            $store,
            $source->toDateString(),
            $source->addDays(6)->toDateString()
        );

        $payloads = [];

        foreach ($assignments as $assignment) {
            $shift = $assignment->shift;

            if ($shift === null) {
                continue;
            }

            $dayIndex = $this->weeks->dayIndexFor(\Carbon\CarbonImmutable::parse($shift->shift_date), $source);

            if ($dayIndex === null) {
                continue;
            }

            $payloads[] = [
                'employee_id' => (int) $assignment->employee_id,
                'shift_date' => $target->addDays($dayIndex)->toDateString(),
                'start_time' => substr((string) $shift->start_time, 0, 5),
                'end_time' => substr((string) $shift->end_time, 0, 5),
                'label' => $shift->label,
                'shift_type' => $shift->shift_type,
                'note' => $shift->note,
            ];
        }

        return $this->queue($store, 'copy_week', $target->toDateString(), $payloads, $mode, $userId, [
            'source_week_start_date' => $source->toDateString(),
        ]);
    }

    public function applyTemplate(Store $store, ScheduleTemplate $template, string $targetWeek, string $mode, ?int $userId): ScheduleBulkOperation
    {
        $settings = $store->settings();
        $target = $this->weeks->normalizeWeekStart($targetWeek, $this->weeks->weekStartDow($settings));

        $payloads = $this->templates->toShiftPayloads($template->load('shifts'), $target);

        return $this->queue($store, 'apply_template', $target->toDateString(), $payloads, $mode, $userId, [
            'schedule_template_id' => $template->id,
        ]);
    }

    /**
     * A raw, freeform list of shifts for one week — the one-hit alternative to
     * looping `POST /shifts` per shift from the frontend. Each item is
     * day-index relative (0=Tue..6=Mon, matching the grid), not tied to any
     * existing week or template, unlike copyWeek/applyTemplate above.
     *
     * @param  array<int, array{employee_id:int, day_index:int, start_time:string, end_time:string,
     *                           label?:string, shift_type?:string, note?:string, position_label?:string}>  $shifts
     */
    public function createShifts(Store $store, string $weekStart, array $shifts, string $mode, ?int $userId): ScheduleBulkOperation
    {
        $target = $this->weeks->normalizeWeekStart($weekStart, $this->weeks->weekStartDow($store->settings()));

        $payloads = array_map(fn (array $shift) => array_filter([
            'employee_id' => (int) $shift['employee_id'],
            'shift_date' => $target->addDays((int) $shift['day_index'])->toDateString(),
            'start_time' => $shift['start_time'],
            'end_time' => $shift['end_time'],
            'label' => $shift['label'] ?? null,
            'shift_type' => $shift['shift_type'] ?? null,
            'note' => $shift['note'] ?? null,
            'position_label' => $shift['position_label'] ?? null,
        ], fn ($value) => $value !== null), $shifts);

        return $this->queue($store, 'bulk_create', $target->toDateString(), $payloads, $mode, $userId);
    }

    public function clearWeek(Store $store, string $week, ?int $userId): ScheduleBulkOperation
    {
        $settings = $store->settings();
        $target = $this->weeks->normalizeWeekStart($week, $this->weeks->weekStartDow($settings));

        return $this->queue($store, 'clear_week', $target->toDateString(), [], 'replace', $userId);
    }

    /**
     * Queue the push of a published week: one `sync` item per shift Humanity
     * does not have yet, deletions included. Parked shifts are retried too —
     * publishing again is the natural "try that again" for a manager.
     *
     * Returns null when the week has nothing to push.
     */
    public function publishWeek(Store $store, CarbonImmutable $weekStart, ?int $userId): ?ScheduleBulkOperation
    {
        $shifts = Shift::withTrashed()
            ->forStore((int) $store->id)
            ->inDateRange($weekStart->toDateString(), $weekStart->addDays(6)->toDateString())
            ->whereIn('sync_status', [Shift::SYNC_DRAFT, Shift::SYNC_PARKED])
            ->with(['assignments' => fn ($query) => $query->withTrashed()])
            ->orderBy('shift_date')
            ->orderBy('start_time')
            ->get();

        if ($shifts->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($store, $weekStart, $shifts, $userId) {
            $operation = ScheduleBulkOperation::query()->create([
                'store_id' => $store->id,
                'type' => 'publish_week',
                'status' => ScheduleBulkOperation::STATUS_QUEUED,
                'week_start_date' => $weekStart->toDateString(),
                'total_items' => $shifts->count(),
                'params' => [],
                'requested_by_user_id' => $userId,
            ]);

            foreach ($shifts->values() as $sequence => $shift) {
                // Person and slot ride along so a failed item names what it was,
                // like every other bulk failure, even once the shift is deleted.
                $operation->items()->create([
                    'sequence' => $sequence,
                    'action' => 'sync',
                    'shift_id' => (int) $shift->id,
                    'employee_id' => $shift->assignments->first()?->employee_id,
                    'shift_date' => $shift->shift_date->toDateString(),
                    'payload' => [
                        'shift_id' => (int) $shift->id,
                        'shift_date' => $shift->shift_date->toDateString(),
                        'start_time' => substr((string) $shift->start_time, 0, 5),
                        'end_time' => substr((string) $shift->end_time, 0, 5),
                        'removed' => $shift->trashed(),
                    ],
                ]);
            }

            ProcessBulkOperationJob::dispatch($operation->id);

            return $operation;
        });
    }

    /**
     * Build the item list and hand it to the queue.
     *
     * Items are grouped BY DAY, and within a day the deletes come before the
     * creates. The obvious alternative — every delete first, then every create
     * — is what this deliberately avoids: a throttle between the two phases
     * would leave the target week deleted in Humanity and not yet rebuilt,
     * i.e. an empty published schedule. Pairing them per day bounds that
     * damage to the single day being rewritten when the throttle lands.
     */
    private function queue(
        Store $store,
        string $type,
        string $targetWeek,
        array $createPayloads,
        string $mode,
        ?int $userId,
        array $extra = [],
    ): ScheduleBulkOperation {
        $target = \Carbon\CarbonImmutable::parse($targetWeek);

        $deletes = [];

        if ($mode === 'replace' || $type === 'clear_week') {
            $existing = $this->shifts->assignmentsForRange(
                $store,
                $target->toDateString(),
                $target->addDays(6)->toDateString()
            );

            foreach ($existing as $assignment) {
                if ($assignment->shift !== null) {
                    $deletes[] = [
                        'shift_id' => (int) $assignment->shift_id,
                        'shift_date' => (string) $assignment->shift->shift_date->toDateString(),
                    ];
                }
            }

            $deletes = collect($deletes)->unique('shift_id')->values()->all();
        }

        return DB::transaction(function () use ($store, $type, $targetWeek, $createPayloads, $deletes, $mode, $userId, $extra) {
            $operation = ScheduleBulkOperation::query()->create([
                'store_id' => $store->id,
                'type' => $type,
                'status' => ScheduleBulkOperation::STATUS_QUEUED,
                'week_start_date' => $targetWeek,
                'source_week_start_date' => $extra['source_week_start_date'] ?? null,
                'schedule_template_id' => $extra['schedule_template_id'] ?? null,
                'total_items' => count($deletes) + count($createPayloads),
                'params' => ['mode' => $mode],
                'requested_by_user_id' => $userId,
            ]);

            $sequence = 0;

            foreach ($this->itemsByDay($deletes, $createPayloads) as $item) {
                $operation->items()->create($item + ['sequence' => $sequence++]);
            }

            ProcessBulkOperationJob::dispatch($operation->id);

            return $operation;
        });
    }

    /**
     * Interleave deletes and creates into one day-ordered item list.
     *
     * Within a day the delete must precede the create, or a `replace` would
     * remove the shift it just wrote. Across days the order is chronological,
     * so a run cut short by a throttle has completed the EARLIEST days —
     * Monday exists everywhere before anyone gets Sunday.
     *
     * An item with no date (a delete whose shift row has since gone) sorts
     * last: it cannot be attributed to a day, and it is never the part of the
     * week a manager needs first.
     *
     * @param  array<int, array{shift_id:int, shift_date?:string}>  $deletes
     * @param  array<int, array<string, mixed>>  $createPayloads
     * @return array<int, array<string, mixed>>
     */
    private function itemsByDay(array $deletes, array $createPayloads): array
    {
        $byDay = [];

        foreach ($deletes as $delete) {
            $byDay[$delete['shift_date'] ?? '9999-12-31']['delete'][] = [
                'action' => 'delete',
                'shift_date' => $delete['shift_date'] ?? null,
                'shift_id' => $delete['shift_id'],
                'payload' => $delete,
            ];
        }

        foreach ($createPayloads as $payload) {
            $byDay[$payload['shift_date'] ?? '9999-12-31']['create'][] = [
                'action' => 'create',
                'shift_date' => $payload['shift_date'] ?? null,
                'employee_id' => $payload['employee_id'],
                'payload' => $payload,
            ];
        }

        ksort($byDay);

        $items = [];

        foreach ($byDay as $day) {
            foreach (array_merge($day['delete'] ?? [], $day['create'] ?? []) as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    public function present(ScheduleBulkOperation $operation, bool $withItems = true): array
    {
        $data = [
            'id' => (string) $operation->id,
            'type' => $operation->type,
            'status' => $operation->status,
            'total' => (int) $operation->total_items,
            'succeeded' => (int) $operation->succeeded_items,
            'failed' => (int) $operation->failed_items,
            'progress_percent' => $operation->progressPercent(),
            'week_start_date' => $operation->week_start_date?->toDateString(),
            'started_at' => $operation->started_at?->toIso8601String(),
            'finished_at' => $operation->finished_at?->toIso8601String(),
            'error' => $operation->error,
        ];

        if ($withItems) {
            // Only the failures matter to the UI — a successful copy-week would
            // otherwise ship 70 rows nobody reads.
            $data['items'] = $operation->items()
                ->where('status', 'failed')
                ->with('employee')
                ->orderBy('sequence')
                ->get()
                ->map(fn ($item) => [
                    'sequence' => (int) $item->sequence,
                    'action' => $item->action,
                    'status' => $item->status,
                    'employee_id' => $item->employee_id === null ? null : (string) $item->employee_id,
                    'employee_name' => $item->employee === null
                        ? null
                        : trim("{$item->employee->first_name} {$item->employee->last_name}"),
                    'shift_date' => $item->payload['shift_date'] ?? null,
                    'start_time' => $item->payload['start_time'] ?? null,
                    'end_time' => $item->payload['end_time'] ?? null,
                    'error_code' => $item->error_code,
                    'error_message' => $item->error_message,
                ])
                ->values()
                ->all();
        }

        return $data;
    }
}
