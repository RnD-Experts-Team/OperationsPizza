<?php

namespace Tests\Feature\Tcp;

use App\Jobs\PublishOutboxEventJob;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\HumanityLocation;
use App\Models\OperationsOutboxEvent;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpWorkSegment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * clock:notify-not-clocked-out: the Store Manager hears once about each open
 * punch that has outlived its shift (or 10 hours with no shift to go by).
 */
class NotClockedOutNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->store = Store::query()->create(['id' => 1, 'store_number' => '03759-00001', 'name' => 'Downtown']);
        HumanityLocation::query()->create([
            'store_id' => 1, 'humanity_location_id' => 'LOC1', 'name' => 'Downtown', 'timezone' => 'America/Chicago',
        ]);

        // 2026-08-06 22:00 UTC is the planned end used below (5:00 PM Chicago).
        Carbon::setTestNow('2026-08-06 22:20:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_is_due_thirty_minutes_after_the_planned_end_and_not_before(): void
    {
        $this->openSegment('A', 'Sara', 'Khalil', '2026-08-06 14:00:00', plannedEnd: '2026-08-06 22:00:00');

        $this->artisan('clock:notify-not-clocked-out');
        $this->assertSame(0, OperationsOutboxEvent::count(), 'only 20 minutes past the end');

        Carbon::setTestNow('2026-08-06 22:30:00');
        $this->artisan('clock:notify-not-clocked-out');

        $data = $this->sole()['data'];
        $this->assertSame(['Store Manager'], $data['roles']);
        $this->assertSame(['03759-00001'], $data['stores']);
        $this->assertSame('employee_not_clocked_out', $data['payload']['type']);
        $this->assertSame("Sara Khalil hasn't clocked out at Store 03759-00001", $data['payload']['title']);
        $this->assertSame('Sara Khalil: shift ended 5:00 PM', $data['payload']['body']);
        $this->assertSame('/dashboard/scheduling?store=03759-00001', $data['payload']['action_url']);
        Queue::assertPushed(PublishOutboxEventJob::class);
    }

    public function test_with_no_plan_it_is_due_after_ten_hours_on_the_clock(): void
    {
        // In at 11:05 AM Chicago (16:05 UTC); 9h 55m later it is not due yet.
        $this->openSegment('A', 'Omar', 'Haddad', '2026-08-06 16:05:00');
        Carbon::setTestNow('2026-08-07 02:00:00');
        $this->artisan('clock:notify-not-clocked-out');
        $this->assertSame(0, OperationsOutboxEvent::count());

        Carbon::setTestNow('2026-08-07 02:17:00');
        $this->artisan('clock:notify-not-clocked-out');

        $this->assertSame('Omar Haddad: on the clock since 11:05 AM (10h 12m)', $this->sole()['data']['payload']['body']);
    }

    public function test_a_plan_that_ended_before_the_punch_began_does_not_count(): void
    {
        // Linked to yesterday's shift: the 10 hour rule applies, not the plan.
        $this->openSegment('A', 'Omar', 'Haddad', '2026-08-06 16:05:00', plannedEnd: '2026-08-06 15:00:00');

        $this->artisan('clock:notify-not-clocked-out');
        $this->assertSame(0, OperationsOutboxEvent::count());

        Carbon::setTestNow('2026-08-07 02:10:00');
        $this->artisan('clock:notify-not-clocked-out');
        $this->assertSame(1, OperationsOutboxEvent::count());
    }

    public function test_each_punch_alerts_once(): void
    {
        $segment = $this->openSegment('A', 'Sara', 'Khalil', '2026-08-06 14:00:00', plannedEnd: '2026-08-06 21:00:00');

        $this->artisan('clock:notify-not-clocked-out');
        $this->artisan('clock:notify-not-clocked-out');

        $this->assertSame(1, OperationsOutboxEvent::count());
        $this->assertNotNull($segment->fresh()->clock_out_notified_at);
    }

    public function test_an_already_notified_punch_is_skipped(): void
    {
        $segment = $this->openSegment('A', 'Sara', 'Khalil', '2026-08-06 14:00:00', plannedEnd: '2026-08-06 21:00:00');
        $segment->forceFill(['clock_out_notified_at' => '2026-08-06 22:00:00'])->saveQuietly();

        $this->artisan('clock:notify-not-clocked-out');

        $this->assertSame(0, OperationsOutboxEvent::count());
    }

    public function test_a_closed_punch_is_skipped(): void
    {
        $segment = $this->openSegment('A', 'Sara', 'Khalil', '2026-08-06 14:00:00', plannedEnd: '2026-08-06 21:00:00');
        $segment->forceFill(['time_out' => '2026-08-06 17:00:00', 'ends_at_utc' => '2026-08-06 22:00:00'])->saveQuietly();

        $this->artisan('clock:notify-not-clocked-out');

        $this->assertSame(0, OperationsOutboxEvent::count());
    }

    public function test_a_punch_older_than_a_day_is_let_go(): void
    {
        $segment = $this->openSegment('A', 'Sara', 'Khalil', '2026-08-05 21:00:00');

        $this->artisan('clock:notify-not-clocked-out');

        $this->assertSame(0, OperationsOutboxEvent::count());
        $this->assertNull($segment->fresh()->clock_out_notified_at);
    }

    public function test_two_due_punches_at_one_store_make_one_event_naming_both(): void
    {
        $this->openSegment('A', 'Sara', 'Khalil', '2026-08-06 14:00:00', plannedEnd: '2026-08-06 21:00:00');
        $this->openSegment('B', 'Omar', 'Haddad', '2026-08-06 15:00:00', plannedEnd: '2026-08-06 21:30:00');

        $this->artisan('clock:notify-not-clocked-out');

        $payload = $this->sole()['data']['payload'];
        $this->assertSame("2 employees haven't clocked out at Store 03759-00001", $payload['title']);
        $this->assertStringContainsString('Sara Khalil', $payload['body']);
        $this->assertStringContainsString('Omar Haddad', $payload['body']);
        $this->assertSame(2, TcpWorkSegment::whereNotNull('clock_out_notified_at')->count());
    }

    /** The single outbox envelope the run recorded. */
    private function sole(): array
    {
        $this->assertSame(1, OperationsOutboxEvent::count());

        return OperationsOutboxEvent::query()->firstOrFail()->payload;
    }

    private function openSegment(string $tcpId, string $first, string $last, string $startsUtc, ?string $plannedEnd = null): TcpWorkSegment
    {
        // Employee ids come from HiringPizza, so they are not auto-assigned.
        $employee = Employee::query()->create([
            'id' => Employee::query()->max('id') + 1,
            'first_name' => $first, 'last_name' => $last, 'active' => true, 'tcp_employee_id' => $tcpId,
        ]);

        $actualShiftId = null;

        if ($plannedEnd !== null) {
            $shift = Shift::query()->create([
                'store_id' => 1,
                'shift_date' => '2026-08-06',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'starts_at_utc' => '2026-08-06 14:00:00',
                'ends_at_utc' => $plannedEnd,
                'duration_minutes' => 480,
                'crosses_midnight' => false,
                'shift_type' => 'custom',
            ]);
            $assignment = ShiftAssignment::query()->create(['shift_id' => $shift->id, 'employee_id' => $employee->id]);

            $actualShiftId = ActualShift::query()->create([
                'store_id' => 1,
                'employee_id' => $employee->id,
                'shift_assignment_id' => $assignment->id,
                'shift_date' => '2026-08-06',
                'start_time' => '09:00:00',
                'starts_at_utc' => $startsUtc,
                'duration_minutes' => 480,
                'time_variance' => ActualShift::VARIANCE_DIFFERS,
                'review_state' => ActualShift::REVIEW_UNREVIEWED,
            ])->id;
        }

        return TcpWorkSegment::query()->create([
            'tcp_work_segment_id' => $tcpId,
            'actual_shift_id' => $actualShiftId,
            'employee_id' => $employee->id,
            'store_id' => 1,
            'tcp_employee_id' => $tcpId,
            'origin' => TcpWorkSegment::ORIGIN_DISCOVERED,
            'time_in' => $startsUtc,
            'starts_at_utc' => $startsUtc,
        ]);
    }
}
