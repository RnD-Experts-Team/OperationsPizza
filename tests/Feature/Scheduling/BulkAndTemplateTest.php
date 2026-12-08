<?php

namespace Tests\Feature\Scheduling;

use App\Jobs\ProcessBulkOperationJob;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\HumanityLocation;
use App\Models\HumanityPosition;
use App\Models\HumanityPositionMap;
use App\Models\ScheduleBulkOperation;
use App\Models\Shift;
use App\Models\Store;
use App\Services\Humanity\FakeHumanityClient;
use App\Services\Scheduling\ActualShiftService;
use App\Services\Scheduling\BulkOperationService;
use App\Services\Scheduling\PublishedScheduleService;
use App\Services\Scheduling\ScheduleTemplateService;
use App\Services\Scheduling\ShiftWriteService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkAndTemplateTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private FakeHumanityClient $humanity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->create([
            'id' => 1,
            'store_number' => '03759-00001',
            'name' => 'Downtown',
            'timezone' => 'America/Chicago',
        ]);
        $this->store->settings();

        HumanityLocation::query()->create(['store_id' => 1, 'humanity_location_id' => 'LOC1', 'name' => 'Downtown']);
        HumanityPosition::query()->create(['humanity_position_id' => 'POS1', 'humanity_location_id' => 'LOC1', 'name' => 'Kitchen']);
        HumanityPositionMap::query()->create(['store_id' => 1, 'position_id' => null, 'humanity_position_id' => 'POS1', 'is_default' => true]);

        // The TCP job-code catalog. Recording an ACTUAL now writes the hours
        // through to TCP — it is the system of record for worked time — so the
        // review cases below need the clocking side wired up too.
        \App\Models\TcpJobCode::query()->create([
            'tcp_job_code_id' => 'JOB1',
            'description' => 'Kitchen - 3759-01',
            'store_number' => '03759-00001',
            'clockable' => true,
            'is_active' => true,
        ]);

        foreach ([501 => 'Marco', 502 => 'Sofia'] as $id => $firstName) {
            Employee::query()->create([
                'id' => $id,
                'first_name' => $firstName,
                'last_name' => 'Test',
                'active' => true,
                'humanity_employee_id' => (string) (88000 + $id),
                'tcp_employee_id' => (string) $id,
                'position_label' => 'Kitchen',
            ]);

            EmployeeStore::query()->create([
                'employee_id' => $id,
                'store_number' => '03759-00001',
                'store_id' => 1,
                'status' => 'hired',
                'active' => true,
            ]);
        }

        $this->humanity = app(FakeHumanityClient::class);
        $this->humanity->seedLocation('LOC1');
        $this->humanity->seedPosition('POS1', 'Kitchen', 'LOC1');
        $this->humanity->seedEmployee('88501');
        $this->humanity->seedEmployee('88502');

        $tcp = app(\App\Services\Tcp\FakeTcpClient::class);
        $tcp->seedEmployee('501');
        $tcp->seedEmployee('502');
        $tcp->seedJobCode('JOB1', 'Kitchen');

        config([
            'humanity.writes_enabled' => true,
            'humanity.requests_per_second' => 0,
            'tcp.driver' => 'fake',
            'tcp.writes_enabled' => true,
        ]);
    }

    private function seedWeek(string $weekStart = '2026-08-04'): void
    {
        $writer = app(ShiftWriteService::class);

        $writer->create($this->store, [
            'employee_id' => 501,
            'shift_date' => $weekStart,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'label' => 'Morning',
            'shift_type' => 'morning',
        ]);

        $writer->create($this->store, [
            'employee_id' => 502,
            'shift_date' => date('Y-m-d', strtotime($weekStart . ' +2 days')),
            'start_time' => '16:00',
            'end_time' => '22:00',
            'label' => 'Evening',
            'shift_type' => 'evening',
        ]);
    }

    /**
     * Drain the operation the way a queue worker would.
     *
     * The job processes ONE day per run and re-dispatches itself for the next,
     * so a single handle() call no longer finishes a week. Tests dispatch onto
     * the null queue, so the yield is invisible here — loop until the
     * operation reports itself finished instead.
     */
    private function runBulk(ScheduleBulkOperation $operation): ScheduleBulkOperation
    {
        // One slice per day of the week, plus headroom for a dateless slice.
        for ($slice = 0; $slice < 10; $slice++) {
            app(ProcessBulkOperationJob::class, ['operationId' => $operation->id])
                ->handle(app(ShiftWriteService::class));

            $operation = $operation->fresh();

            if (!in_array($operation->status, [
                ScheduleBulkOperation::STATUS_QUEUED,
                ScheduleBulkOperation::STATUS_PROCESSING,
            ], true)) {
                break;
            }
        }

        return $operation;
    }

    public function test_copy_week_recreates_every_shift_on_the_target_week(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = app(BulkOperationService::class)
            ->copyWeek($this->store, '2026-08-04', '2026-08-11', 'replace', null);

        $this->assertSame(ScheduleBulkOperation::STATUS_QUEUED, $operation->status);
        $this->assertSame(2, $operation->total_items);

        $operation = $this->runBulk($operation);

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        $this->assertSame(2, $operation->succeeded_items);

        // Same day offsets, one week later.
        $copied = Shift::query()->whereBetween('shift_date', ['2026-08-11', '2026-08-17'])->get();
        $this->assertCount(2, $copied);
        $this->assertContains('2026-08-11', $copied->pluck('shift_date')->map->toDateString()->all());
        $this->assertContains('2026-08-13', $copied->pluck('shift_date')->map->toDateString()->all());
    }

    public function test_replace_mode_sequences_deletes_before_creates(): void
    {
        $this->seedWeek('2026-08-04');
        $this->seedWeek('2026-08-11'); // target already has shifts

        $operation = app(BulkOperationService::class)
            ->copyWeek($this->store, '2026-08-04', '2026-08-11', 'replace', null);

        // Deletes are their own items and go first, so a mid-run failure is
        // visible rather than silently doubling the week.
        $items = $operation->items()->orderBy('sequence')->get();
        $this->assertSame('delete', $items->first()->action);
        $this->assertSame(2, $items->where('action', 'delete')->count());
        $this->assertSame(2, $items->where('action', 'create')->count());

        $operation = $this->runBulk($operation);

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        $this->assertSame(2, Shift::query()->whereBetween('shift_date', ['2026-08-11', '2026-08-17'])->count());
    }

    public function test_copy_week_only_writes_drafts(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = $this->runBulk(
            app(BulkOperationService::class)->copyWeek($this->store, '2026-08-04', '2026-08-11', 'merge', null)
        );

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        $this->assertSame(
            [Shift::SYNC_DRAFT],
            Shift::query()->whereBetween('shift_date', ['2026-08-11', '2026-08-17'])->pluck('sync_status')->unique()->values()->all()
        );
        // Building a week costs Humanity nothing.
        $this->assertCount(0, $this->humanity->shifts);
    }

    public function test_publishing_pushes_the_week_and_keeps_going_past_a_failure(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = app(BulkOperationService::class)
            ->publishWeek($this->store, CarbonImmutable::parse('2026-08-04'), null);

        $this->assertSame('publish_week', $operation->type);
        $this->assertSame(2, $operation->total_items);

        $this->humanity->failNext('createShift');

        $operation = $this->runBulk($operation);

        // No rollback by design: the shifts that did go out stay out.
        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED_WITH_ERRORS, $operation->status);
        $this->assertSame(1, $operation->succeeded_items);
        $this->assertSame(1, $operation->failed_items);
        $this->assertCount(1, $this->humanity->shifts);

        $presented = app(BulkOperationService::class)->present($operation);
        $this->assertCount(1, $presented['items']);
        $this->assertNotNull($presented['items'][0]['error_message']);
        // The failed item names the person and slot so a manager can fix it.
        $this->assertNotNull($presented['items'][0]['employee_name']);
        $this->assertSame('09:00', $presented['items'][0]['start_time']);
    }

    public function test_retry_failed_pushes_only_the_failures(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = app(BulkOperationService::class)
            ->publishWeek($this->store, CarbonImmutable::parse('2026-08-04'), null);

        $this->humanity->failNext('createShift');
        $operation = $this->runBulk($operation);
        $this->assertSame(1, $operation->failed_items);

        $operation->items()->where('status', 'failed')->update(['status' => 'pending']);
        $operation->update(['failed_items' => 0, 'status' => ScheduleBulkOperation::STATUS_QUEUED]);

        $operation = $this->runBulk($operation);

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        // Two shifts in Humanity, not three: the one that went out the first
        // time was not pushed again.
        $this->assertCount(2, $this->humanity->shifts);
        $this->assertSame(0, Shift::query()->where('sync_status', '!=', Shift::SYNC_SYNCED)->count());
    }

    public function test_a_week_with_nothing_unpublished_queues_nothing(): void
    {
        $this->seedWeek('2026-08-04');

        $this->runBulk(app(BulkOperationService::class)
            ->publishWeek($this->store, CarbonImmutable::parse('2026-08-04'), null));

        $this->assertNull(app(BulkOperationService::class)
            ->publishWeek($this->store, CarbonImmutable::parse('2026-08-04'), null));
    }

    public function test_clear_week_deletes_everything_in_the_week(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = $this->runBulk(
            app(BulkOperationService::class)->clearWeek($this->store, '2026-08-04', null)
        );

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        $this->assertSame(0, Shift::query()->count());
        $this->assertCount(0, $this->humanity->shifts);
    }

    public function test_create_shifts_accepts_a_raw_list_by_day_index(): void
    {
        $operation = $this->runBulk(
            app(BulkOperationService::class)->createShifts($this->store, '2026-08-04', [
                ['employee_id' => 501, 'day_index' => 0, 'start_time' => '09:00', 'end_time' => '17:00', 'label' => 'Morning'],
                ['employee_id' => 502, 'day_index' => 3, 'start_time' => '16:00', 'end_time' => '22:00', 'label' => 'Evening'],
            ], 'merge', null)
        );

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);
        $this->assertSame(2, $operation->succeeded_items);

        $created = Shift::query()->whereBetween('shift_date', ['2026-08-04', '2026-08-10'])->get();
        $this->assertCount(2, $created);
        // day_index 0/3 from a Tuesday week start -> Tue/Fri.
        $this->assertContains('2026-08-04', $created->pluck('shift_date')->map->toDateString()->all());
        $this->assertContains('2026-08-07', $created->pluck('shift_date')->map->toDateString()->all());
    }

    public function test_create_shifts_in_replace_mode_clears_the_week_first(): void
    {
        $this->seedWeek('2026-08-04');

        $operation = $this->runBulk(
            app(BulkOperationService::class)->createShifts($this->store, '2026-08-04', [
                ['employee_id' => 501, 'day_index' => 1, 'start_time' => '10:00', 'end_time' => '18:00'],
            ], 'replace', null)
        );

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);

        // The two seeded shifts are gone, only the new one remains.
        $remaining = Shift::query()->whereBetween('shift_date', ['2026-08-04', '2026-08-10'])->get();
        $this->assertCount(1, $remaining);
        $this->assertSame('2026-08-05', $remaining->first()->shift_date->toDateString());
    }

    public function test_a_template_captures_a_week_by_day_index_and_reapplies_it(): void
    {
        $this->seedWeek('2026-08-04');

        $template = app(ScheduleTemplateService::class)
            ->createFromWeek($this->store, 'Standard Week', 'The usual', '2026-08-04', null);

        $this->assertSame(2, $template->shift_count);
        // Week-relative, which is what makes it reusable on any week.
        $this->assertSame([0, 2], $template->shifts->pluck('day_index')->sort()->values()->all());

        $operation = $this->runBulk(
            app(BulkOperationService::class)->applyTemplate($this->store, $template, '2026-08-18', 'merge', null)
        );

        $this->assertSame(ScheduleBulkOperation::STATUS_COMPLETED, $operation->status);

        $applied = Shift::query()->whereBetween('shift_date', ['2026-08-18', '2026-08-24'])->get();
        $this->assertCount(2, $applied);
        $this->assertContains('2026-08-18', $applied->pluck('shift_date')->map->toDateString()->all());
        $this->assertContains('2026-08-20', $applied->pluck('shift_date')->map->toDateString()->all());
    }

    public function test_confirming_a_planned_shift_creates_a_matching_actual(): void
    {
        $this->seedWeek('2026-08-04');

        $assignment = Shift::query()->first()->assignments()->first();

        $actual = app(ActualShiftService::class)->confirmPlanned($this->store, $assignment);

        $this->assertSame(ActualShift::VARIANCE_MATCHES, $actual->time_variance);
        $this->assertSame(ActualShift::REVIEW_WORKED, $actual->review_state);
        $this->assertSame($assignment->id, $actual->shift_assignment_id);
        $this->assertSame(480, $actual->duration_minutes);
    }

    public function test_an_actual_with_different_times_is_derived_as_modified(): void
    {
        $this->seedWeek('2026-08-04');

        $assignment = Shift::query()->first()->assignments()->first();

        $actual = app(ActualShiftService::class)->upsert($this->store, [
            'employee_id' => 501,
            'shift_assignment_id' => $assignment->id,
            'shift_date' => '2026-08-04',
            'start_time' => '10:00',
            'end_time' => '17:00',
            'note' => 'Clocked in an hour late',
        ]);

        // Status is derived, never taken from the client, so it can't drift
        // from the times it describes.
        $this->assertSame(ActualShift::VARIANCE_DIFFERS, $actual->time_variance);
        $this->assertSame(420, $actual->duration_minutes);
    }

    public function test_ad_hoc_coverage_with_no_planned_shift_is_added(): void
    {
        $actual = app(ActualShiftService::class)->upsert($this->store, [
            'employee_id' => 502,
            'shift_date' => '2026-08-05',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'note' => 'Covered for Marco',
        ]);

        $this->assertSame(ActualShift::VARIANCE_UNPLANNED, $actual->time_variance);
        $this->assertNull($actual->shift_assignment_id);
    }

    public function test_reviewing_the_same_assignment_twice_amends_rather_than_duplicates(): void
    {
        $this->seedWeek('2026-08-04');
        $assignment = Shift::query()->first()->assignments()->first();

        app(ActualShiftService::class)->confirmPlanned($this->store, $assignment);
        app(ActualShiftService::class)->markAbsent($this->store, $assignment, 4, 'No call, no show');

        $this->assertSame(1, ActualShift::query()->count());
        $this->assertSame(ActualShift::REVIEW_ABSENT, ActualShift::sole()->review_state);
    }

    public function test_a_shift_on_the_last_day_of_the_week_is_included(): void
    {
        // Regression: `date`-cast columns are written as "Y-m-d H:i:s", so a
        // plain `<= '2026-08-10'` comparison excluded the final day and the
        // Monday column silently came back empty.
        app(ShiftWriteService::class)->create($this->store, [
            'employee_id' => 501,
            'shift_date' => '2026-08-10', // day_index 6 of the Tue-start week
            'start_time' => '09:00',
            'end_time' => '17:00',
        ]);

        $assignments = app(\App\Services\Scheduling\ShiftQueryService::class)
            ->assignmentsForRange($this->store, '2026-08-04', '2026-08-10');

        $this->assertCount(1, $assignments);
    }

    public function test_publishing_freezes_the_week_and_supersedes_the_previous_record(): void
    {
        $this->seedWeek('2026-08-04');

        $service = app(PublishedScheduleService::class);

        $first = $service->publish($this->store, '2026-08-04');
        $this->assertSame(2, $first->shift_count);
        $this->assertCount(2, $first->shift_snapshot);

        $second = $service->publish($this->store, '2026-08-04');

        // "The published week" must never be ambiguous.
        $this->assertNotNull($first->fresh()->unpublished_at);
        $this->assertNull($second->unpublished_at);
    }
}
