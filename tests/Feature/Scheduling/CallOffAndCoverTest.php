<?php

namespace Tests\Feature\Scheduling;

use App\Models\AbsenceReason;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\HumanityLocation;
use App\Models\HumanityPosition;
use App\Models\HumanityPositionMap;
use App\Models\PublishedSchedule;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\Store;
use App\Models\TcpJobCode;
use App\Models\TcpWorkSegment;
use App\Models\User;
use App\Services\Humanity\Dto\HumanityShiftResult;
use App\Services\Humanity\FakeHumanityClient;
use App\Services\Humanity\PendingShiftSyncService;
use App\Services\Reconciliation\HumanityShiftReconciler;
use App\Services\Scheduling\ShiftWriteService;
use App\Services\Tcp\FakeTcpClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Calling off a scheduled shift, taking it back, and covering it — and the
 * reasons list it draws on.
 *
 * The week is Tuesday-start, so 2026-08-04 opens it. Marco (501) works
 * 09:00–17:00 that Tuesday; Sara (502) is the cover.
 */
class CallOffAndCoverTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/stores/03759-00001';

    private Store $store;
    private FakeHumanityClient $humanity;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.auth_server.base_url' => 'http://auth.test',
            'services.auth_server.verify_path' => '/api/v1/auth/token/verify',
            'services.auth_server.service_name' => 'operations-system',
            'services.auth_server.call_token' => 'service-token',
            'humanity.writes_enabled' => true,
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

        $this->store = Store::query()->create([
            'id' => 1,
            'store_number' => '03759-00001',
            'name' => 'Downtown',
            'timezone' => 'America/Chicago',
        ]);
        $this->store->settings();

        HumanityLocation::query()->create(['store_id' => 1, 'humanity_location_id' => 'LOC1', 'name' => 'Downtown']);
        HumanityPosition::query()->create(['humanity_position_id' => 'POS1', 'humanity_location_id' => 'LOC1', 'name' => 'Kitchen']);
        HumanityPositionMap::query()->create(['store_id' => 1, 'position_label' => null, 'humanity_position_id' => 'POS1', 'is_default' => true]);

        foreach ([501 => ['Marco', '88213'], 502 => ['Sara', '88300'], 503 => ['Omar', '88400']] as $id => [$name, $humanityId]) {
            Employee::query()->create([
                'id' => $id,
                'first_name' => $name,
                'last_name' => 'Test',
                'active' => true,
                'current_status' => 'hired',
                'humanity_employee_id' => $humanityId,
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

        TcpJobCode::query()->create([
            'tcp_job_code_id' => 'JOB1',
            'description' => 'Kitchen - 3759-01',
            'store_number' => '03759-00001',
            'clockable' => true,
            'is_active' => true,
        ]);

        $tcp = app(FakeTcpClient::class);
        $tcp->seedJobCode('JOB1', 'Kitchen');

        foreach ([501 => 'Marco', 502 => 'Sara', 503 => 'Omar'] as $id => $name) {
            $tcp->seedEmployee((string) $id, ['firstName' => $name, 'lastName' => 'Test']);
        }

        $this->humanity = app(FakeHumanityClient::class);
        $this->humanity->seedLocation('LOC1');
        $this->humanity->seedPosition('POS1', 'Kitchen', 'LOC1');
        $this->humanity->seedEmployee('88213', ['eid' => '501']);
        $this->humanity->seedEmployee('88300', ['eid' => '502']);
        $this->humanity->seedEmployee('88400', ['eid' => '503']);
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer 1|test-token', 'Accept' => 'application/json'];
    }

    private function reasonId(string $name): int
    {
        return (int) AbsenceReason::query()->where('name', $name)->value('id');
    }

    /** Marco's Tuesday shift, pushed to Humanity (so it is `synced`). */
    private function syncedShift(array $overrides = []): ShiftAssignment
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $overrides + [
            'employee_id' => 501,
            'shift_date' => '2026-08-04',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'label' => 'Morning',
            'shift_type' => 'morning',
        ]);

        app(PendingShiftSyncService::class)->publishOne($shift->fresh());

        return $shift->assignments()->sole();
    }

    private function publishWeek(): void
    {
        PublishedSchedule::query()->create([
            'store_id' => 1,
            'week_start_date' => '2026-08-04',
            'week_label' => 'Aug 4 – Aug 10',
            'shift_snapshot' => [],
            'published_at' => now(),
        ]);
    }

    private function humanityStaff(ShiftAssignment $assignment): array
    {
        return $this->humanity->shifts[$assignment->shift->fresh()->humanity_shift_id]->employeeIds;
    }

    private function callOff(ShiftAssignment $assignment, array $body = []): TestResponse
    {
        return $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/call-off", $body + [
            'absence_reason_id' => $this->reasonId('Sick'),
        ], $this->headers());
    }

    private function cover(ShiftAssignment $assignment, int $employeeId = 502, array $body = []): TestResponse
    {
        return $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/cover", $body + ['employee_id' => $employeeId], $this->headers());
    }

    private function reconcile(): void
    {
        app(HumanityShiftReconciler::class)->reconcile(
            $this->store,
            CarbonImmutable::parse('2026-08-01'),
            CarbonImmutable::parse('2026-08-31'),
        );
    }

    // -------------------------------------------------------- absence reasons

    public function test_the_reasons_are_seeded_in_order(): void
    {
        $this->getJson('/api/v1/absence-reasons', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Sick')
            ->assertJsonPath('data.3.name', 'No call no show')
            ->assertJsonPath('data.4.name', 'Other')
            ->assertJsonCount(5, 'data');
    }

    public function test_a_reason_can_be_created_renamed_reordered_and_retired(): void
    {
        $created = $this->postJson('/api/v1/absence-reasons', ['name' => 'Family emergency'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.is_active', true)
            // Appended to the end of the picker.
            ->assertJsonPath('data.sort_order', 6);

        $id = $created->json('data.id');

        $this->postJson("/api/v1/absence-reasons/{$id}", ['name' => 'Family matter', 'sort_order' => 0], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.name', 'Family matter');

        $this->postJson("/api/v1/absence-reasons/{$id}", ['is_active' => false], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Retired, not deleted: still listed, and first by its new order.
        $this->getJson('/api/v1/absence-reasons', $this->headers())
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0.name', 'Family matter');
    }

    public function test_reason_names_are_unique_and_unknown_ids_are_404(): void
    {
        $this->postJson('/api/v1/absence-reasons', ['name' => 'Sick'], $this->headers())->assertStatus(422);
        $this->postJson('/api/v1/absence-reasons/999', ['name' => 'x'], $this->headers())->assertNotFound();
    }

    public function test_a_retired_reason_cannot_be_used_for_a_new_absence(): void
    {
        $assignment = $this->syncedShift();
        AbsenceReason::query()->where('name', 'Other')->update(['is_active' => false]);

        $this->callOff($assignment, ['absence_reason_id' => $this->reasonId('Other')])->assertStatus(422);

        $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/absent-actual", [
            'absence_reason_id' => $this->reasonId('Other'),
        ], $this->headers())->assertStatus(422);

        $this->assertSame(0, ActualShift::query()->count());
    }

    // ---------------------------------------------------------------- call-off

    public function test_a_call_off_releases_the_assignment_and_records_the_absence(): void
    {
        $assignment = $this->syncedShift();

        // 09:00 in Chicago (CDT) is 14:00 UTC, so 11:00 UTC is three hours' notice.
        $response = $this->callOff($assignment, [
            'absence_reason_id' => $this->reasonId('Sick'),
            'note' => 'Flu',
            'called_off_at' => '2026-08-04T11:00:00Z',
        ])->assertOk();

        $response->assertJsonPath('data.assignment.assignment_status', 'released')
            ->assertJsonPath('data.assignment.call_off.absence_reason', 'Sick')
            ->assertJsonPath('data.assignment.call_off.notice_minutes', 180)
            ->assertJsonPath('data.actual_shift.review_state', 'absent')
            ->assertJsonPath('data.actual_shift.absence_reason', 'Sick')
            ->assertJsonPath('data.actual_shift.notice_minutes', 180)
            ->assertJsonPath('data.actual_shift.note', 'Flu');

        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);

        $actual = ActualShift::sole();
        $this->assertSame($assignment->id, $actual->shift_assignment_id);
        $this->assertSame($this->reasonId('Sick'), $actual->absence_reason_id);
        $this->assertSame('2026-08-04 11:00:00', $actual->called_off_at->utc()->toDateTimeString());
    }

    public function test_called_off_at_defaults_to_now(): void
    {
        $assignment = $this->syncedShift();

        $this->travelTo(CarbonImmutable::parse('2026-08-04 12:00:00', 'UTC'));
        $this->callOff($assignment)->assertOk();

        $this->assertSame('2026-08-04 12:00:00', ActualShift::sole()->called_off_at->utc()->toDateTimeString());
    }

    public function test_a_call_off_on_an_unpublished_week_stays_local(): void
    {
        $assignment = $this->syncedShift();
        $shift = $assignment->shift->fresh();
        $this->assertSame(Shift::SYNC_SYNCED, $shift->sync_status);

        $this->callOff($assignment)->assertOk();

        // Humanity still has Marco on it; the next publish carries the change.
        $this->assertSame(['88213'], $this->humanityStaff($assignment));
        $this->assertSame(Shift::SYNC_DRAFT, $shift->fresh()->sync_status);

        app(PendingShiftSyncService::class)->publishOne($shift->fresh());

        $this->assertSame([], $this->humanityStaff($assignment));
    }

    public function test_a_call_off_on_a_published_week_unassigns_in_humanity_at_once(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();

        $this->callOff($assignment)->assertOk();

        $this->assertSame([], $this->humanityStaff($assignment));
        $this->assertSame(Shift::SYNC_SYNCED, $assignment->shift->fresh()->sync_status);

        // Our own write must not read as an edit made in Humanity.
        $hash = $assignment->shift->fresh()->humanity_hash;
        $this->reconcile();
        $this->assertSame($hash, $assignment->shift->fresh()->humanity_hash);
        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
    }

    public function test_a_throttled_unassign_is_saved_and_left_to_the_retry_sweep(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();

        $this->humanity->throttleNext('unassignEmployees');

        $this->callOff($assignment)->assertOk();

        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
        $this->assertSame(Shift::SYNC_PENDING, $assignment->shift->fresh()->sync_status);
        $this->assertSame(['88213'], $this->humanityStaff($assignment));

        // The sweep makes Humanity match the local row, staffing included.
        app(PendingShiftSyncService::class)->syncOne($assignment->shift->fresh());

        $this->assertSame([], $this->humanityStaff($assignment));
    }

    public function test_a_humanity_failure_rejects_the_call_off_and_saves_nothing(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();

        $this->humanity->failNext('unassignEmployees');

        $this->callOff($assignment)->assertStatus(502);

        $this->assertSame(ShiftAssignment::STATUS_ASSIGNED, $assignment->fresh()->status);
        $this->assertSame(0, ActualShift::query()->count());
    }

    public function test_a_call_off_with_punches_is_refused(): void
    {
        $assignment = $this->syncedShift();
        $shift = $assignment->shift->fresh();

        TcpWorkSegment::query()->create([
            'tcp_work_segment_id' => 'SEG1',
            'employee_id' => 501,
            'store_id' => 1,
            'tcp_employee_id' => '501',
            'tcp_job_code_id' => 'JOB1',
            'origin' => TcpWorkSegment::ORIGIN_DISCOVERED,
            'time_in' => '2026-08-04 09:02:00',
            'time_out' => null,
            'starts_at_utc' => $shift->starts_at_utc->addMinutes(2),
            'ends_at_utc' => null,
        ]);

        $this->callOff($assignment)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'HAS_PUNCHES');

        $this->assertSame(ShiftAssignment::STATUS_ASSIGNED, $assignment->fresh()->status);
        $this->assertSame(0, ActualShift::query()->count());
    }

    public function test_calling_off_twice_is_refused(): void
    {
        $assignment = $this->syncedShift();

        $this->callOff($assignment)->assertOk();
        $this->callOff($assignment)->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_CALLED_OFF');
    }

    public function test_a_call_off_needs_a_reason_and_a_shift_of_this_store(): void
    {
        $assignment = $this->syncedShift();

        $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/call-off", [], $this->headers())->assertStatus(422);
        $this->postJson(self::BASE.'/shift-assignments/9999/call-off', ['absence_reason_id' => 1], $this->headers())->assertNotFound();
    }

    public function test_a_call_off_can_be_undone(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();
        $this->callOff($assignment)->assertOk();

        $this->deleteJson(self::BASE."/shift-assignments/{$assignment->id}/call-off", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.assignment.assignment_status', 'assigned')
            ->assertJsonPath('data.assignment.call_off', null);

        $this->assertSame(ShiftAssignment::STATUS_ASSIGNED, $assignment->fresh()->status);
        $this->assertSame(0, ActualShift::query()->count());
        // Put back in Humanity at once, since the week is published.
        $this->assertSame(['88213'], $this->humanityStaff($assignment));

        // And it can be called off again afterwards.
        $this->callOff($assignment)->assertOk();
        $this->assertSame(1, ActualShift::query()->count());
    }

    public function test_undoing_a_call_off_that_never_happened_is_refused(): void
    {
        $assignment = $this->syncedShift();

        $this->deleteJson(self::BASE."/shift-assignments/{$assignment->id}/call-off", [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'NOT_CALLED_OFF');
    }

    public function test_a_call_off_cannot_be_undone_once_covered(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();
        $this->cover($assignment)->assertCreated();

        $this->deleteJson(self::BASE."/shift-assignments/{$assignment->id}/call-off", [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'COVER_EXISTS');

        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
        $this->assertSame(1, ActualShift::query()->count());
    }

    public function test_the_absent_routes_take_a_reason(): void
    {
        $assignment = $this->syncedShift();

        $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/absent-actual", [], $this->headers())
            ->assertStatus(422);

        $created = $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/absent-actual", [
            'absence_reason_id' => $this->reasonId('No call no show'),
        ], $this->headers())->assertCreated()
            ->assertJsonPath('data.absence_reason', 'No call no show')
            // Nobody told us, so there is no call and no notice.
            ->assertJsonPath('data.called_off_at', null)
            ->assertJsonPath('data.notice_minutes', null);

        $id = $created->json('data.id');

        $this->postJson(self::BASE."/actual-shifts/{$id}/absent", [], $this->headers())->assertStatus(422);

        $this->postJson(self::BASE."/actual-shifts/{$id}/absent", [
            'absence_reason_id' => $this->reasonId('Sick'),
        ], $this->headers())->assertOk()->assertJsonPath('data.absence_reason', 'Sick');

        // The update route states an absence too, so it says why as well.
        $this->postJson(self::BASE."/actual-shifts/{$id}", ['review_state' => 'absent'], $this->headers())->assertStatus(422);
    }

    public function test_leaving_an_absence_clears_its_reason(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();
        $actualId = ActualShift::sole()->id;

        $this->postJson(self::BASE."/shift-assignments/{$assignment->id}/confirm-actual", [], $this->headers())->assertCreated()
            ->assertJsonPath('data.review_state', 'worked')
            ->assertJsonPath('data.absence_reason', null)
            ->assertJsonPath('data.called_off_at', null);

        $this->assertSame($actualId, ActualShift::sole()->id);
    }

    // ------------------------------------------------------------------- cover

    public function test_a_cover_is_a_new_assignment_linked_to_the_one_it_covers(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        $response = $this->cover($assignment)->assertCreated();

        $cover = ShiftAssignment::query()->where('employee_id', 502)->sole();

        $response->assertJsonPath('data.assignment.id', (string) $cover->id)
            ->assertJsonPath('data.assignment.employee_id', '502')
            ->assertJsonPath('data.assignment.assignment_status', 'assigned')
            ->assertJsonPath('data.assignment.covers_assignment_id', (string) $assignment->id)
            ->assertJsonPath('data.covers.assignment_status', 'released');

        $this->assertSame($assignment->shift_id, $cover->shift_id);
        $this->assertSame($assignment->id, $cover->covers_assignment_id);
        $this->assertSame('88300', $cover->humanity_employee_id);

        // The call-off and its absence are untouched.
        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
        $this->assertSame('absent', ActualShift::sole()->review_state);
    }

    public function test_a_cover_on_a_published_week_is_assigned_in_humanity_at_once(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();
        $this->callOff($assignment)->assertOk();

        $this->cover($assignment)->assertCreated();

        $this->assertSame(['88300'], $this->humanityStaff($assignment));
        $this->assertSame(Shift::SYNC_SYNCED, $assignment->shift->fresh()->sync_status);
    }

    public function test_a_cover_on_an_unpublished_week_waits_for_the_publish(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();
        $this->cover($assignment)->assertCreated();

        $this->assertSame(['88213'], $this->humanityStaff($assignment));
        $this->assertSame(Shift::SYNC_DRAFT, $assignment->shift->fresh()->sync_status);

        app(PendingShiftSyncService::class)->publishOne($assignment->shift->fresh());

        // Only who is working it: the person who called off is not put back.
        $this->assertSame(['88300'], $this->humanityStaff($assignment));
    }

    public function test_only_a_called_off_shift_can_be_covered_and_only_once(): void
    {
        $assignment = $this->syncedShift();

        $this->cover($assignment)->assertStatus(409)->assertJsonPath('error.code', 'NOT_CALLED_OFF');

        $this->callOff($assignment)->assertOk();
        $this->cover($assignment, 502)->assertCreated();
        $this->cover($assignment, 503)->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_COVERED');
    }

    public function test_the_person_who_called_off_cannot_cover_themselves(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        $this->cover($assignment, 501)->assertStatus(422)->assertJsonPath('error.code', 'COVER_IS_CALLER');
    }

    public function test_a_cover_has_to_be_free(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        // Sara is already working 10:00–14:00 that day.
        app(ShiftWriteService::class)->create($this->store, [
            'employee_id' => 502,
            'shift_date' => '2026-08-04',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $this->cover($assignment, 502)->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_CONFLICT');
        $this->assertSame(0, ShiftAssignment::query()->where('covers_assignment_id', $assignment->id)->count());

        // The manager has seen the warning and goes ahead.
        $this->cover($assignment, 502, ['force' => true])->assertCreated();
    }

    public function test_a_cover_must_belong_to_the_store(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        $this->cover($assignment, 999)->assertNotFound();
    }

    public function test_someone_taken_off_the_shift_earlier_can_cover_it(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        $this->cover($assignment, 502)->assertCreated();
        // Sara's cover is removed...
        ShiftAssignment::query()->where('employee_id', 502)->delete();

        // ...and she can be put back without tripping the unique pair.
        $this->cover($assignment, 502)->assertCreated();
        $this->assertSame(1, ShiftAssignment::query()->where('employee_id', 502)->count());
    }

    public function test_a_cover_can_call_off_too_and_be_covered_in_turn(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();
        $this->cover($assignment, 502)->assertCreated();

        $sara = ShiftAssignment::query()->where('employee_id', 502)->sole();
        $this->callOff($sara, ['absence_reason_id' => $this->reasonId('Emergency')])->assertOk();
        $this->cover($sara, 503)->assertCreated()
            ->assertJsonPath('data.assignment.covers_assignment_id', (string) $sara->id);

        $this->assertSame(2, ActualShift::query()->count());
    }

    // --------------------------------------------------- the rest of the system

    public function test_editing_the_shift_edits_the_active_assignment_not_the_called_off_one(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();
        $this->cover($assignment)->assertCreated();

        $shift = $assignment->shift->fresh();

        app(ShiftWriteService::class)->update($this->store, $shift, ['start_time' => '10:00', 'end_time' => '18:00']);

        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
        $this->assertSame(501, $assignment->fresh()->employee_id);
        $this->assertSame([502], $shift->assignments()->where('status', 'assigned')->pluck('employee_id')->all());
        $this->assertSame('10:00:00', $shift->fresh()->start_time);
    }

    public function test_the_week_shows_the_call_off_but_does_not_count_it(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment, ['called_off_at' => '2026-08-04T11:00:00Z'])->assertOk();

        $week = $this->getJson(self::BASE.'/schedule/week?week_start=2026-08-04', $this->headers())->assertOk();

        $week->assertJsonCount(1, 'data.shifts')
            ->assertJsonPath('data.shifts.0.assignment_status', 'released')
            ->assertJsonPath('data.shifts.0.call_off.absence_reason', 'Sick')
            ->assertJsonPath('data.shifts.0.call_off.notice_minutes', 180)
            // Nobody works it, so it is neither hours nor cost.
            ->assertJsonPath('data.stats.total_shifts', 0)
            ->assertJsonPath('data.stats.total_hours', 0);

        $this->cover($assignment)->assertCreated();

        $this->getJson(self::BASE.'/schedule/week?week_start=2026-08-04', $this->headers())
            ->assertJsonCount(2, 'data.shifts')
            ->assertJsonPath('data.stats.total_shifts', 1)
            ->assertJsonPath('data.stats.total_hours', 8)
            ->assertJsonPath('data.conflicts', []);
    }

    public function test_a_called_off_shift_does_not_block_the_same_person_elsewhere(): void
    {
        $assignment = $this->syncedShift();
        $this->callOff($assignment)->assertOk();

        // Marco was released from 09:00–17:00, so he is free for it.
        app(ShiftWriteService::class)->create($this->store, [
            'employee_id' => 501,
            'shift_date' => '2026-08-04',
            'start_time' => '12:00',
            'end_time' => '16:00',
        ]);

        $this->assertSame(2, ShiftAssignment::query()->where('employee_id', 501)->count());
    }

    public function test_the_reconciler_does_not_erase_a_call_off(): void
    {
        $assignment = $this->syncedShift();
        $this->publishWeek();
        $this->callOff($assignment)->assertOk();

        // Somebody changes the shift in Humanity itself, so the reconciler
        // re-reads its staffing.
        $humanityId = $assignment->shift->fresh()->humanity_shift_id;
        $remote = $this->humanity->shifts[$humanityId];
        $this->humanity->shifts[$humanityId] = new HumanityShiftResult(
            shiftId: $remote->shiftId,
            positionId: $remote->positionId,
            locationId: $remote->locationId,
            startDate: $remote->startDate,
            startTime: $remote->startTime,
            endDate: $remote->endDate,
            endTime: $remote->endTime,
            employeeIds: [],
            title: $remote->title,
            note: 'Changed in Humanity',
            slots: $remote->slots,
            published: $remote->published,
        );

        $this->reconcile();

        $this->assertSame('Changed in Humanity', $assignment->shift->fresh()->note);
        $this->assertSame(ShiftAssignment::STATUS_RELEASED, $assignment->fresh()->status);
        $this->assertNull($assignment->fresh()->deleted_at);
    }
}
