<?php

namespace Tests\Feature\Api;

use App\Models\AbsenceReason;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\HumanityPosition;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpWorkSegment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two shared-secret feeds the Data service's Perfect Day task generator
 * polls: published shifts overlapping a window, and recent clock-outs.
 */
class PerfectDayFeedTest extends TestCase
{
    use RefreshDatabase;

    private const SHIFTS = '/api/v1/perfect-day/shifts';

    private const CLOCK_OUTS = '/api/v1/perfect-day/clock-outs';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.x_secret_key' => 'test-secret']);

        foreach ([1 => '03759-00001', 2 => '03759-00002'] as $id => $number) {
            Store::query()->create(['id' => $id, 'store_number' => $number, 'name' => "Store {$id}", 'timezone' => 'America/Chicago']);
        }

        HumanityPosition::query()->create(['humanity_position_id' => 'POS1', 'humanity_location_id' => 'LOC1', 'name' => 'Kitchen']);

        $this->employee(501, 'Marco', 'Rossi', 'Cashier');
        $this->employee(502, 'Sara', 'Lee', null);
    }

    private function employee(int $id, string $first, string $last, ?string $position): void
    {
        Employee::query()->create([
            'id' => $id,
            'first_name' => $first,
            'last_name' => $last,
            'active' => true,
            'current_status' => 'hired',
            'position_label' => $position,
        ]);
    }

    private function feed(string $url, array $query = [], string $secret = 'test-secret')
    {
        return $this->withHeaders(['X-Secret-Key' => $secret, 'Accept' => 'application/json'])
            ->get($url.'?'.http_build_query($query));
    }

    /** One shift (UTC instants) with its assignments: [employee id, status, covers]. */
    private function shift(int $storeId, string $startsUtc, string $endsUtc, array $assignments, array $attributes = []): Shift
    {
        $shift = Shift::query()->create($attributes + [
            'store_id' => $storeId,
            'humanity_position_id' => 'POS1',
            'shift_date' => substr($startsUtc, 0, 10),
            'start_time' => substr($startsUtc, 11, 8),
            'end_time' => substr($endsUtc, 11, 8),
            'starts_at_utc' => $startsUtc,
            'ends_at_utc' => $endsUtc,
            'duration_minutes' => 480,
            'sync_status' => Shift::SYNC_SYNCED,
        ]);

        foreach ($assignments as [$employeeId, $status, $covers]) {
            $shift->assignments()->create([
                'employee_id' => $employeeId,
                'status' => $status,
                'covers_assignment_id' => $covers,
            ]);
        }

        return $shift;
    }

    private function segment(string $id, int $employeeId, int $storeId, string $in, ?string $out): TcpWorkSegment
    {
        return TcpWorkSegment::query()->create([
            'tcp_work_segment_id' => $id,
            'employee_id' => $employeeId,
            'store_id' => $storeId,
            'tcp_employee_id' => (string) $employeeId,
            'origin' => TcpWorkSegment::ORIGIN_DISCOVERED,
            'time_in' => $in,
            'time_out' => $out,
            'starts_at_utc' => $in,
            'ends_at_utc' => $out,
        ]);
    }

    // ------------------------------------------------------------------ shifts

    public function test_both_feeds_need_the_secret_key(): void
    {
        $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'], 'wrong')->assertUnauthorized();
        $this->feed(self::CLOCK_OUTS, ['since' => '2026-08-04T00:00:00Z'], 'wrong')->assertUnauthorized();
        $this->getJson(self::SHIFTS.'?from=2026-08-04T00:00:00Z&to=2026-08-05T00:00:00Z')->assertUnauthorized();
    }

    public function test_the_window_is_required_and_has_to_be_ordered(): void
    {
        $this->feed(self::SHIFTS)->assertStatus(422);
        $this->feed(self::SHIFTS, ['from' => '2026-08-05T00:00:00Z', 'to' => '2026-08-04T00:00:00Z'])->assertStatus(422);
        $this->feed(self::CLOCK_OUTS)->assertStatus(422);
    }

    public function test_shifts_come_back_one_row_per_assignment_released_ones_included(): void
    {
        $shift = $this->shift(1, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[501, 'released', null]]);
        $calledOff = $shift->assignments()->sole();
        $cover = $shift->assignments()->create(['employee_id' => 502, 'status' => 'assigned', 'covers_assignment_id' => $calledOff->id]);

        ActualShift::query()->create([
            'store_id' => 1,
            'employee_id' => 501,
            'shift_assignment_id' => $calledOff->id,
            'shift_date' => '2026-08-04',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'starts_at_utc' => '2026-08-04 14:00:00',
            'ends_at_utc' => '2026-08-04 22:00:00',
            'duration_minutes' => 480,
            'review_state' => 'absent',
            'time_variance' => 'matches',
            'absence_reason_id' => AbsenceReason::query()->where('name', 'Sick')->value('id'),
        ]);

        $response = $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'])->assertOk();

        $response->assertExactJson(['data' => [
            [
                'shift_id' => $shift->id,
                'assignment_id' => $calledOff->id,
                'assignment_status' => 'released',
                'covers_assignment_id' => null,
                'store_number' => '03759-00001',
                'employee_id' => 501,
                'employee_name' => 'Marco Rossi',
                'position' => 'Kitchen',
                'starts_at_utc' => '2026-08-04T14:00:00Z',
                'ends_at_utc' => '2026-08-04T22:00:00Z',
                'absence_reason' => 'Sick',
                'has_unpublished_changes' => false,
            ],
            [
                'shift_id' => $shift->id,
                'assignment_id' => $cover->id,
                'assignment_status' => 'assigned',
                'covers_assignment_id' => $calledOff->id,
                'store_number' => '03759-00001',
                'employee_id' => 502,
                'employee_name' => 'Sara Lee',
                'position' => 'Kitchen',
                'starts_at_utc' => '2026-08-04T14:00:00Z',
                'ends_at_utc' => '2026-08-04T22:00:00Z',
                'absence_reason' => null,
                'has_unpublished_changes' => false,
            ],
        ]]);
    }

    public function test_never_published_and_finished_deletes_stay_out_but_published_before_stays_in(): void
    {
        $this->shift(1, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[501, 'assigned', null]]);
        // Never published: a draft with no Humanity id.
        $this->shift(1, '2026-08-04 15:00:00', '2026-08-04 23:00:00', [[502, 'assigned', null]], ['sync_status' => Shift::SYNC_DRAFT]);
        // Published and on its way: still published, nothing unsent.
        $this->shift(1, '2026-08-04 16:00:00', '2026-08-04 23:00:00', [[502, 'assigned', null]], ['sync_status' => Shift::SYNC_PENDING, 'humanity_shift_id' => 'H2']);
        // Deleted and the delete already reached Humanity.
        $this->shift(1, '2026-08-04 17:00:00', '2026-08-04 23:00:00', [[502, 'assigned', null]], ['humanity_shift_id' => 'H3'])->delete();
        // A deleted assignment on a live shift.
        $live = $this->shift(1, '2026-08-04 18:00:00', '2026-08-04 23:00:00', [[502, 'assigned', null]]);
        $live->assignments()->delete();
        // Outside the window, and ending exactly at its start.
        $this->shift(1, '2026-08-06 14:00:00', '2026-08-06 22:00:00', [[501, 'assigned', null]]);
        $this->shift(1, '2026-08-03 14:00:00', '2026-08-04 00:00:00', [[501, 'assigned', null]]);

        $rows = collect($this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'])->assertOk()->json('data'));

        $this->assertSame(['2026-08-04T14:00:00Z', '2026-08-04T16:00:00Z'], $rows->pluck('starts_at_utc')->all());
        $this->assertSame([false, false], $rows->pluck('has_unpublished_changes')->all());
    }

    public function test_a_published_shift_edited_since_stays_listed_flagged_with_its_current_times(): void
    {
        // Published at 09:00 (14:00Z), then moved to 16:00Z and handed to Sara, unpublished.
        $this->shift(1, '2026-08-04 16:00:00', '2026-08-04 23:00:00', [[502, 'assigned', null]], [
            'sync_status' => Shift::SYNC_DRAFT,
            'humanity_shift_id' => 'H1',
        ]);
        // A parked one (the push failed) is flagged too.
        $this->shift(1, '2026-08-04 17:00:00', '2026-08-04 23:00:00', [[501, 'assigned', null]], [
            'sync_status' => Shift::SYNC_PARKED,
            'humanity_shift_id' => 'H2',
        ]);

        $rows = $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'])->assertOk()->json('data');

        $this->assertCount(2, $rows);
        $this->assertSame('2026-08-04T16:00:00Z', $rows[0]['starts_at_utc']);
        $this->assertSame(502, $rows[0]['employee_id']);
        $this->assertTrue($rows[0]['has_unpublished_changes']);
        $this->assertTrue($rows[1]['has_unpublished_changes']);
    }

    public function test_a_shift_deleted_since_publishing_keeps_showing_until_the_delete_is_published(): void
    {
        $shift = $this->shift(1, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[501, 'assigned', null]], [
            'humanity_shift_id' => 'H1',
        ]);

        // What ShiftWriteService::delete() does to a shift Humanity already has.
        $shift->assignments()->delete();
        $shift->forceFill(['sync_status' => Shift::SYNC_DRAFT])->save();
        $shift->delete();

        $window = ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'];

        $row = $this->feed(self::SHIFTS, $window)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(501, $row['employee_id']);
        $this->assertTrue($row['has_unpublished_changes']);

        // The publish carries the delete to Humanity and settles the row.
        $shift->forceFill(['sync_status' => Shift::SYNC_SYNCED])->save();

        $this->feed(self::SHIFTS, $window)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_shift_overlapping_the_window_edge_is_included(): void
    {
        $this->shift(1, '2026-08-03 20:00:00', '2026-08-04 04:00:00', [[501, 'assigned', null]]);

        $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-04T01:00:00Z'])
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_shifts_can_be_limited_to_stores_and_default_to_all(): void
    {
        $this->shift(1, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[501, 'assigned', null]]);
        $this->shift(2, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[502, 'assigned', null]]);
        $window = ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'];

        $this->feed(self::SHIFTS, $window)->assertJsonCount(2, 'data');

        $only = $this->feed(self::SHIFTS, $window + ['stores' => ['03759-00002']])->assertOk();
        $only->assertJsonCount(1, 'data')->assertJsonPath('data.0.store_number', '03759-00002');
    }

    public function test_the_position_falls_back_to_the_employees_and_an_absence_needs_the_absent_state(): void
    {
        $shift = $this->shift(1, '2026-08-04 14:00:00', '2026-08-04 22:00:00', [[501, 'assigned', null]], ['humanity_position_id' => null]);
        $assignment = $shift->assignments()->sole();

        // Worked, with a stale reason left on it: not an absence.
        ActualShift::query()->create([
            'store_id' => 1,
            'employee_id' => 501,
            'shift_assignment_id' => $assignment->id,
            'shift_date' => '2026-08-04',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'starts_at_utc' => '2026-08-04 14:00:00',
            'ends_at_utc' => '2026-08-04 22:00:00',
            'duration_minutes' => 480,
            'review_state' => 'worked',
            'time_variance' => 'matches',
            'absence_reason_id' => AbsenceReason::query()->value('id'),
        ]);

        $row = $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-05T00:00:00Z'])->assertOk()->json('data.0');

        $this->assertSame('Cashier', $row['position']);
        $this->assertNull($row['absence_reason']);
    }

    public function test_a_large_window_is_not_capped(): void
    {
        foreach (range(0, 599) as $minute) {
            $start = date('Y-m-d H:i:s', strtotime('2026-08-04 00:00:00 UTC') + $minute * 60);
            $this->shift(1, $start, date('Y-m-d H:i:s', strtotime($start.' UTC') + 3600), [[501, ShiftAssignment::STATUS_ASSIGNED, null]]);
        }

        $this->feed(self::SHIFTS, ['from' => '2026-08-04T00:00:00Z', 'to' => '2026-08-06T00:00:00Z'])
            ->assertOk()->assertJsonCount(600, 'data');
    }

    // -------------------------------------------------------------- clock-outs

    public function test_clock_outs_are_closed_segments_ended_since_the_given_instant(): void
    {
        $this->segment('S-OLD', 501, 1, '2026-08-04 08:00:00', '2026-08-04 12:00:00');
        $this->segment('S-EDGE', 501, 1, '2026-08-04 12:00:00', '2026-08-04 16:00:00');
        $this->segment('S-NEW', 502, 2, '2026-08-04 13:00:00', '2026-08-04 20:30:00');
        // On the clock right now: no time out, so not a clock-out.
        $this->segment('S-OPEN', 502, 1, '2026-08-04 19:00:00', null);
        $this->segment('S-GONE', 502, 1, '2026-08-04 13:00:00', '2026-08-04 21:00:00')->delete();

        $response = $this->feed(self::CLOCK_OUTS, ['since' => '2026-08-04T16:00:00Z'])->assertOk();

        $response->assertExactJson(['data' => [
            [
                'segment_id' => 'S-EDGE',
                'store_number' => '03759-00001',
                'employee_id' => 501,
                'employee_name' => 'Marco Rossi',
                'starts_at_utc' => '2026-08-04T12:00:00Z',
                'ends_at_utc' => '2026-08-04T16:00:00Z',
            ],
            [
                'segment_id' => 'S-NEW',
                'store_number' => '03759-00002',
                'employee_id' => 502,
                'employee_name' => 'Sara Lee',
                'starts_at_utc' => '2026-08-04T13:00:00Z',
                'ends_at_utc' => '2026-08-04T20:30:00Z',
            ],
        ]]);
    }

    public function test_clock_outs_can_be_limited_to_stores(): void
    {
        $this->segment('S1', 501, 1, '2026-08-04 08:00:00', '2026-08-04 12:00:00');
        $this->segment('S2', 502, 2, '2026-08-04 08:00:00', '2026-08-04 12:00:00');

        $this->feed(self::CLOCK_OUTS, ['since' => '2026-08-04T00:00:00Z', 'stores' => ['03759-00001']])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.segment_id', 'S1');
    }
}
