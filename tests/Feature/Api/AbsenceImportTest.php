<?php

namespace Tests\Feature\Api;

use App\Models\AbsenceReason;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\PublishedSchedule;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpWorkSegment;
use App\Services\Humanity\FakeHumanityClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /api/v1/perfect-day/absences/import: the Data service's old call-off and
 * no-call-no-show debriefs, recorded as absences on the shifts they were about.
 */
class AbsenceImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/perfect-day/absences/import';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.x_secret_key' => 'test-secret']);

        foreach ([1 => '03759-00001', 2 => '03759-00002'] as $id => $number) {
            Store::query()->create(['id' => $id, 'store_number' => $number, 'name' => "Store {$id}", 'timezone' => 'America/Chicago']);
        }

        foreach ([501 => 'Marco', 502 => 'Sara'] as $id => $name) {
            Employee::query()->create([
                'id' => $id,
                'first_name' => $name,
                'last_name' => 'Test',
                'active' => true,
                'current_status' => 'hired',
                'humanity_employee_id' => (string) (88000 + $id),
            ]);

            foreach (['03759-00001' => 1, '03759-00002' => 2] as $number => $storeId) {
                EmployeeStore::query()->create([
                    'employee_id' => $id,
                    'store_number' => $number,
                    'store_id' => $storeId,
                    'status' => 'hired',
                    'active' => true,
                ]);
            }
        }
    }

    private function row(array $overrides = []): array
    {
        return $overrides + [
            'debrief_id' => 9001,
            'store_number' => '03759-00001',
            'employee_id' => 501,
            'date' => '2026-07-14',
            'type' => 'call_off',
            'note' => 'Said he was ill',
            'created_at' => '2026-07-14T10:30:00Z',
        ];
    }

    private function import(array $rows, string $secret = 'test-secret')
    {
        return $this->withHeaders(['X-Secret-Key' => $secret, 'Accept' => 'application/json'])
            ->postJson(self::URL, ['rows' => $rows]);
    }

    /** A past shift (store-local date 2026-07-14, 09:00-17:00 Chicago) for one employee. */
    private function shift(int $employeeId = 501, array $attributes = [], int $storeId = 1): ShiftAssignment
    {
        $shift = Shift::query()->create($attributes + [
            'store_id' => $storeId,
            'shift_date' => '2026-07-14',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'starts_at_utc' => '2026-07-14 14:00:00',
            'ends_at_utc' => '2026-07-14 22:00:00',
            'duration_minutes' => 480,
            'sync_status' => Shift::SYNC_SYNCED,
            'humanity_shift_id' => 'H'.random_int(1000, 999999),
        ]);

        return $shift->assignments()->create(['employee_id' => $employeeId, 'status' => 'assigned', 'humanity_employee_id' => (string) (88000 + $employeeId)]);
    }

    private function reasonId(string $name): int
    {
        return (int) AbsenceReason::query()->where('name', $name)->value('id');
    }

    public function test_a_call_off_debrief_becomes_an_absence_under_other(): void
    {
        $assignment = $this->shift();

        $this->import([$this->row()])->assertOk()->assertExactJson(['results' => [
            ['debrief_id' => 9001, 'matched' => true, 'assignment_id' => $assignment->id],
        ]]);

        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);

        $actual = ActualShift::sole();
        $this->assertSame($assignment->id, $actual->shift_assignment_id);
        $this->assertSame('absent', $actual->review_state);
        $this->assertSame($this->reasonId('Other'), $actual->absence_reason_id);
        $this->assertSame('2026-07-14 10:30:00', $actual->called_off_at->utc()->toDateTimeString());
        $this->assertSame('Said he was ill', $actual->manager_note);
        $this->assertSame(9001, $actual->imported_debrief_id);
        $this->assertNull($actual->reviewed_by_user_id);
        // 14:00Z shift start, told at 10:30Z: three and a half hours' notice.
        $this->assertSame(210, $actual->noticeMinutes());
    }

    public function test_a_no_call_no_show_has_its_own_reason_and_no_call_time(): void
    {
        $assignment = $this->shift();

        $this->import([$this->row(['type' => 'no_call_no_show', 'note' => null])])
            ->assertOk()->assertJsonPath('results.0.matched', true);

        $actual = ActualShift::sole();
        $this->assertSame($this->reasonId('No call no show'), $actual->absence_reason_id);
        $this->assertNull($actual->called_off_at);
        $this->assertNull($actual->manager_note);
        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
    }

    public function test_nothing_goes_to_humanity_and_the_shift_is_left_as_it_was(): void
    {
        $assignment = $this->shift();
        PublishedSchedule::query()->create([
            'store_id' => 1,
            'week_start_date' => '2026-07-14',
            'shift_snapshot' => [],
            'published_at' => '2026-07-10 12:00:00',
        ]);
        $humanity = app(FakeHumanityClient::class);

        $this->import([$this->row()])->assertOk()->assertJsonPath('results.0.matched', true);

        $this->assertSame([], $humanity->calls);
        $this->assertSame(Shift::SYNC_SYNCED, $assignment->shift->fresh()->sync_status);
    }

    public function test_it_matches_on_the_store_local_date_and_a_shift_published_before(): void
    {
        // A late shift: 23:00 on the 14th in Chicago is already the 15th in UTC.
        $late = $this->shift(501, ['start_time' => '23:00:00', 'end_time' => '23:59:00', 'starts_at_utc' => '2026-07-15 04:00:00', 'ends_at_utc' => '2026-07-15 04:59:00']);
        // Edited since it was published: a draft Humanity still holds.
        $edited = $this->shift(502, ['sync_status' => Shift::SYNC_DRAFT]);

        $this->import([
            $this->row(['debrief_id' => 1]),
            $this->row(['debrief_id' => 2, 'employee_id' => 502]),
        ])->assertOk()
            ->assertJsonPath('results.0.assignment_id', $late->id)
            ->assertJsonPath('results.1.assignment_id', $edited->id);
    }

    public function test_it_does_not_match_what_it_should_not(): void
    {
        $this->shift();
        // Never published: a draft Humanity has never had.
        $this->shift(502, ['sync_status' => Shift::SYNC_DRAFT, 'humanity_shift_id' => null]);
        // Deleted.
        $deleted = $this->shift(502, ['shift_date' => '2026-07-16', 'starts_at_utc' => '2026-07-16 14:00:00', 'ends_at_utc' => '2026-07-16 22:00:00']);
        $deleted->shift->delete();

        $results = $this->import([
            $this->row(['debrief_id' => 1, 'date' => '2026-07-15']),           // another day
            $this->row(['debrief_id' => 2, 'store_number' => '03759-00002']),  // another store
            $this->row(['debrief_id' => 3, 'store_number' => '99999-00000']),  // no such store
            $this->row(['debrief_id' => 4, 'employee_id' => 999]),             // no such employee
            $this->row(['debrief_id' => 5, 'employee_id' => 502]),             // never published
            $this->row(['debrief_id' => 6, 'employee_id' => 502, 'date' => '2026-07-16']), // deleted
        ])->assertOk()->json('results');

        $this->assertSame([false, false, false, false, false, false], array_column($results, 'matched'));
        $this->assertArrayNotHasKey('assignment_id', $results[0]);
        $this->assertSame(0, ActualShift::query()->count());
        $this->assertSame(0, ShiftAssignment::query()->where('status', 'released')->count());
    }

    public function test_someone_who_worked_the_shift_is_not_marked_absent(): void
    {
        $assignment = $this->shift();

        TcpWorkSegment::query()->create([
            'tcp_work_segment_id' => 'SEG1',
            'employee_id' => 501,
            'store_id' => 1,
            'tcp_employee_id' => '501',
            'origin' => TcpWorkSegment::ORIGIN_DISCOVERED,
            'time_in' => '2026-07-14 09:00:00',
            'time_out' => '2026-07-14 17:00:00',
            'starts_at_utc' => '2026-07-14 14:00:00',
            'ends_at_utc' => '2026-07-14 22:00:00',
        ]);

        $this->import([$this->row()])->assertOk()->assertJsonPath('results.0.matched', false);

        $this->assertSame(ShiftAssignment::STATUS_ASSIGNED, $assignment->fresh()->status);
        $this->assertSame(0, ActualShift::query()->count());
    }

    public function test_a_shift_already_absent_for_another_reason_is_left_alone(): void
    {
        $assignment = $this->shift();

        ActualShift::query()->create([
            'store_id' => 1,
            'employee_id' => 501,
            'shift_assignment_id' => $assignment->id,
            'shift_date' => '2026-07-14',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'starts_at_utc' => '2026-07-14 14:00:00',
            'ends_at_utc' => '2026-07-14 22:00:00',
            'duration_minutes' => 480,
            'review_state' => 'absent',
            'time_variance' => 'matches',
            'absence_reason_id' => $this->reasonId('Sick'),
        ]);

        $this->import([$this->row()])->assertOk()->assertJsonPath('results.0.matched', false);

        $actual = ActualShift::sole();
        $this->assertSame($this->reasonId('Sick'), $actual->absence_reason_id);
        $this->assertNull($actual->imported_debrief_id);
        $this->assertSame(ShiftAssignment::STATUS_ASSIGNED, $assignment->fresh()->status);
    }

    public function test_importing_the_same_debrief_again_creates_nothing(): void
    {
        $assignment = $this->shift();

        $first = $this->import([$this->row()])->assertOk()->json('results');
        $second = $this->import([$this->row(), $this->row()])->assertOk()->json('results');

        $this->assertSame($first[0], $second[0]);
        $this->assertSame($first[0], $second[1]);
        $this->assertSame($assignment->id, $second[0]['assignment_id']);
        $this->assertSame(1, ActualShift::query()->count());
    }

    public function test_two_debriefs_for_one_person_and_day_take_one_shift_each(): void
    {
        $morning = $this->shift();
        $evening = $this->shift(501, ['start_time' => '18:00:00', 'end_time' => '22:00:00', 'starts_at_utc' => '2026-07-14 23:00:00', 'ends_at_utc' => '2026-07-15 03:00:00']);

        $results = $this->import([$this->row(['debrief_id' => 1]), $this->row(['debrief_id' => 2]), $this->row(['debrief_id' => 3])])
            ->assertOk()->json('results');

        $this->assertSame([$morning->id, $evening->id], [$results[0]['assignment_id'], $results[1]['assignment_id']]);
        $this->assertFalse($results[2]['matched']);
    }

    public function test_it_needs_the_secret_key(): void
    {
        $this->import([$this->row()], 'wrong')->assertUnauthorized();
        $this->postJson(self::URL, ['rows' => [$this->row()]])->assertUnauthorized();
    }

    public function test_the_body_is_validated(): void
    {
        $this->import([])->assertStatus(422);
        $this->import(array_fill(0, 201, $this->row()))->assertStatus(422);
        $this->import([$this->row(['type' => 'late'])])->assertStatus(422);
        $this->import([$this->row(['date' => '14/07/2026'])])->assertStatus(422);
        $this->import([$this->row(['debrief_id' => 'abc'])])->assertStatus(422);
        $this->import([$this->row(['created_at' => 'not a date'])])->assertStatus(422);
        $this->import([['debrief_id' => 1]])->assertStatus(422);
        $this->withHeaders(['X-Secret-Key' => 'test-secret'])->postJson(self::URL, [])->assertStatus(422);
    }

    public function test_two_hundred_rows_are_accepted(): void
    {
        $rows = array_map(fn (int $i) => $this->row(['debrief_id' => $i]), range(1, 200));

        $this->import($rows)->assertOk()->assertJsonCount(200, 'results');
    }

    public function test_a_renamed_reason_is_an_error_not_a_guess(): void
    {
        $this->shift();
        AbsenceReason::query()->where('name', 'Other')->update(['name' => 'Something else']);

        $this->import([$this->row()])->assertStatus(409);
        $this->assertSame(0, ActualShift::query()->count());

        // A batch with no call-off in it does not need that reason.
        $this->import([$this->row(['type' => 'no_call_no_show'])])->assertOk()->assertJsonPath('results.0.matched', true);
    }
}
