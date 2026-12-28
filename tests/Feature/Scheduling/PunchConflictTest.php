<?php

namespace Tests\Feature\Scheduling;

use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\HumanityLocation;
use App\Models\HumanityPosition;
use App\Models\HumanityPositionMap;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpWorkSegment as WorkSegmentRow;
use App\Models\TcpJobCode;
use App\Models\User;
use App\Services\Tcp\Dto\TcpWorkSegment;
use App\Services\Tcp\FakeTcpClient;
use App\Services\Tcp\TcpWorkSegmentSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TCP refuses a second punch over the same hours. What a manager sees then, and
 * the ways we used to end up not knowing about the first one.
 */
class PunchConflictTest extends TestCase
{
    use RefreshDatabase;

    private FakeTcpClient $tcp;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.auth_server.base_url' => 'http://auth.test',
            'services.auth_server.verify_path' => '/api/v1/auth/token/verify',
            'services.auth_server.service_name' => 'operations-system',
            'services.auth_server.call_token' => 'service-token',
            'humanity.writes_enabled' => true,
            // Worked time is written THROUGH to TCP, which is its system of
            // record — so every case below exercises that path against the fake.
            'tcp.driver' => 'fake',
            'tcp.writes_enabled' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake(['auth.test/*' => Http::response([
            'active' => true,
            'subject_type' => 'user',
            'user' => ['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com'],
            'roles' => ['Store Manager'],
            'permissions' => [],
            'ext' => ['authorized' => true],
        ])]);

        User::query()->create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);

        $store = Store::query()->create([
            'id' => 1,
            'store_number' => '03759-00001',
            'name' => 'Downtown',
            'timezone' => 'America/Chicago',
        ]);
        $store->settings();

        HumanityLocation::query()->create(['store_id' => 1, 'humanity_location_id' => 'LOC1', 'name' => 'Downtown']);
        HumanityPosition::query()->create(['humanity_position_id' => 'POS1', 'humanity_location_id' => 'LOC1', 'name' => 'Kitchen']);
        HumanityPositionMap::query()->create(['store_id' => 1, 'position_label' => null, 'humanity_position_id' => 'POS1', 'is_default' => true]);

        // The TCP job-code catalog, as tcp:sync-catalog mirrors it.
        TcpJobCode::query()->create([
            'tcp_job_code_id' => 'JOB1',
            'description' => 'Kitchen - 3759-01',
            'store_number' => '03759-00001',
            'clockable' => true,
            'is_active' => true,
        ]);

        Employee::query()->create([
            'id' => 501,
            'first_name' => 'Marco',
            'last_name' => 'Rossi',
            'active' => true,
            'current_status' => 'hired',
            'humanity_employee_id' => '88213',
            'tcp_employee_id' => '501',
            'position_label' => 'Kitchen',
        ]);

        EmployeeStore::query()->create([
            'employee_id' => 501,
            'store_number' => '03759-00001',
            'store_id' => 1,
            'status' => 'hired',
            'active' => true,
        ]);

        $this->tcp = app(FakeTcpClient::class);
        $this->tcp->seedEmployee('501', ['firstName' => 'Marco', 'lastName' => 'Rossi']);
        $this->tcp->seedJobCode('JOB1', 'Kitchen');

        $this->travelTo('2026-08-06 12:00:00');
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer 1|test-token', 'Accept' => 'application/json'];
    }

    private function plannedAssignment(string $start = '10:00:00', string $end = '16:00:00', ?string $label = 'Kitchen'): ShiftAssignment
    {
        $shift = Shift::query()->create([
            'store_id' => 1,
            'humanity_location_id' => 'LOC1',
            'humanity_position_id' => 'POS1',
            'humanity_shift_id' => 'H' . fake()->unique()->numberBetween(1, 99999),
            'shift_date' => '2026-08-05',
            'start_time' => $start,
            'end_time' => $end,
            'starts_at_utc' => '2026-08-05 15:00:00',
            'ends_at_utc' => '2026-08-05 21:00:00',
            'duration_minutes' => 360,
            'crosses_midnight' => false,
            'label' => $label,
        ]);

        return $shift->assignments()->create([
            'employee_id' => 501,
            'humanity_employee_id' => '88213',
            'status' => 'assigned',
        ]);
    }

    private function punch(string $in = '2026-08-05T09:55:00', ?string $out = '2026-08-05T16:05:00', string $jobCode = 'JOB1'): void
    {
        $this->tcp->seedSegment(new TcpWorkSegment(
            id: '9001', employeeId: '501', jobCodeId: $jobCode, timeIn: $in, timeOut: $out, updatedOn: '2026-08-05T16:05:00',
        ));
    }

    private function confirm(ShiftAssignment $assignment)
    {
        return $this->postJson("/api/v1/stores/03759-00001/shift-assignments/{$assignment->id}/confirm-actual", [], $this->headers());
    }

    private function coverage(string $start = '10:00', string $end = '16:00')
    {
        return $this->postJson('/api/v1/stores/03759-00001/actual-shifts', [
            'employee_id' => 501, 'shift_date' => '2026-08-05', 'start_time' => $start, 'end_time' => $end,
        ], $this->headers());
    }

    /** A store the employee was at before (id above the current one, so it syncs last). */
    private function formerStore(?string $until = '2026-01-01', ?string $joined = '2026-06-01'): Store
    {
        $store = Store::query()->create(['id' => 2, 'store_number' => '03759-00002', 'name' => 'Old', 'timezone' => 'America/Chicago']);
        $store->settings();

        EmployeeStore::query()->create([
            'employee_id' => 501, 'store_number' => '03759-00002', 'store_id' => 2,
            'status' => 'hired', 'active' => false, 'effective_date' => $until,
        ]);
        EmployeeStore::query()->where('store_id', 1)->update(['effective_date' => $joined]);

        TcpJobCode::query()->create([
            'tcp_job_code_id' => 'JOB2', 'description' => 'Kitchen - 3759-02', 'store_number' => '03759-00002',
            'clockable' => true, 'is_active' => true,
        ]);
        TcpJobCode::query()->create([
            'tcp_job_code_id' => '1000', 'description' => 'Regular', 'store_number' => null, 'clockable' => true, 'is_active' => true,
        ]);

        return $store;
    }

    private function syncEveryStore(): void
    {
        foreach (Store::query()->orderBy('id')->get() as $store) {
            app(TcpWorkSegmentSync::class)->sync($store, full: true);
        }
    }

    public function test_a_punch_we_had_not_synced_is_named_and_brought_in(): void
    {
        $assignment = $this->plannedAssignment();
        $this->punch();

        $this->confirm($assignment)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'WORKED_TIME_CONFLICT')
            ->assertJsonPath('message', 'Marco Rossi already has a punch over these hours: 9:55 AM to 4:05 PM. Nothing was saved.')
            ->assertJsonPath('error.punches.0.start_time', '09:55')
            ->assertJsonPath('error.punches.0.end_time', '16:05')
            ->assertJsonPath('error.punches.0.actual_shift_id', (string) ActualShift::sole()->id);

        // The punch is on the schedule against its plan, unjudged and unaltered.
        $this->assertSame($assignment->id, ActualShift::sole()->shift_assignment_id);
        $this->assertSame(ActualShift::REVIEW_UNREVIEWED, ActualShift::sole()->review_state);
        $this->assertSame('2026-08-05T09:55:00', $this->tcp->segments['9001']->timeIn);

        // And now that it is known, the same click works.
        $this->confirm($assignment)->assertStatus(201);
        $this->assertCount(1, $this->tcp->segments);
    }

    public function test_someone_still_on_the_clock_is_named_as_such(): void
    {
        $this->punch(out: null);

        $this->coverage()
            ->assertStatus(409)
            ->assertJsonPath('error.punches.0.end_time', null)
            ->assertJsonPath('message', 'Marco Rossi already has a punch over these hours: 9:55 AM (still on the clock). Nothing was saved.');
    }

    public function test_moving_an_entry_onto_another_punch_names_that_punch_only(): void
    {
        $id = $this->coverage('18:00', '20:00')->assertStatus(201)->json('data.id');
        $this->punch();

        $response = $this->postJson("/api/v1/stores/03759-00001/actual-shifts/{$id}", ['start_time' => '15:00'], $this->headers())
            ->assertStatus(409);

        $this->assertCount(1, $response->json('error.punches'));
        $this->assertSame('09:55', $response->json('error.punches.0.start_time'));
        $this->assertSame('18:00:00', ActualShift::find($id)->start_time);
    }

    public function test_a_punch_with_exactly_these_hours_is_this_entry_already_recorded(): void
    {
        $assignment = $this->plannedAssignment();
        $this->punch('2026-08-05T10:00:00', '2026-08-05T16:00:00');

        $this->confirm($assignment)->assertStatus(201);

        $this->assertCount(1, $this->tcp->segments);
        $this->assertSame($assignment->id, ActualShift::sole()->shift_assignment_id);
        $this->assertSame('9001', WorkSegmentRow::sole()->tcp_work_segment_id);
    }

    public function test_any_other_refusal_still_says_what_tcp_said(): void
    {
        $this->tcp->failNext('createWorkSegment');

        $this->coverage()->assertStatus(502)->assertJsonPath('error.code', 'TCP_WRITE_FAILED');
    }

    public function test_the_original_refusal_survives_when_the_punch_cannot_be_read(): void
    {
        $this->punch();
        $this->tcp->rateLimitNext('listWorkSegments');

        $this->coverage()->assertStatus(502)->assertJsonPath('error.code', 'TCP_WRITE_FAILED');
    }

    public function test_an_entry_is_editable_and_removable_when_tcp_omits_its_id(): void
    {
        $this->tcp->omitIdOnCreate = true;

        $id = $this->coverage()->assertStatus(201)->json('data.id');
        $this->assertSame(1, WorkSegmentRow::count());

        $this->postJson("/api/v1/stores/03759-00001/actual-shifts/{$id}", ['end_time' => '15:30'], $this->headers())->assertOk();
        $this->assertCount(1, $this->tcp->segments);

        $this->deleteJson("/api/v1/stores/03759-00001/actual-shifts/{$id}", [], $this->headers())->assertStatus(204);
        $this->assertCount(0, $this->tcp->segments);
    }

    public function test_a_former_store_does_not_take_the_punch(): void
    {
        $this->formerStore();
        $assignment = $this->plannedAssignment();

        foreach (['JOB1', '1000'] as $code) {
            $this->punch(jobCode: $code);
            $this->syncEveryStore();

            $this->assertSame(1, (int) WorkSegmentRow::sole()->store_id, $code);
            $this->assertSame(1, (int) ActualShift::sole()->store_id, $code);
            $this->assertSame($assignment->id, ActualShift::sole()->shift_assignment_id, $code);
        }
    }

    public function test_hours_from_before_a_transfer_stay_with_the_former_store(): void
    {
        $this->formerStore(joined: '2026-08-06');
        $this->punch(jobCode: '1000');
        $this->syncEveryStore();

        $this->assertSame(2, (int) WorkSegmentRow::sole()->store_id);
    }

    public function test_the_next_full_sync_puts_a_misfiled_punch_back(): void
    {
        $this->formerStore();
        $assignment = $this->plannedAssignment();
        $this->punch();
        $this->syncEveryStore();

        // As the old sync left it.
        WorkSegmentRow::query()->update(['store_id' => 2]);
        ActualShift::query()->update(['store_id' => 2, 'review_state' => 'worked', 'reviewed_at' => now()]);

        $this->syncEveryStore();

        $actual = ActualShift::sole();
        $this->assertSame(1, (int) $actual->store_id);
        $this->assertSame('worked', $actual->review_state);
        $this->assertSame($assignment->id, $actual->shift_assignment_id);
        $this->assertSame($actual->id, WorkSegmentRow::sole()->actual_shift_id);
    }

    public function test_a_punch_at_another_store_is_named_with_its_store(): void
    {
        $this->formerStore();
        $this->punch(jobCode: 'JOB2');

        $this->coverage()
            ->assertStatus(409)
            ->assertJsonPath('error.punches.0.store_number', '03759-00002')
            ->assertJsonPath('error.punches.0.actual_shift_id', null)
            ->assertJsonPath('message', 'Marco Rossi already has a punch over these hours: 9:55 AM to 4:05 PM at store 03759-00002. Nothing was saved.');
    }
}
