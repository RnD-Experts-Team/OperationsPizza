<?php

namespace Tests\Feature\Api;

use App\Models\AbsenceReason;
use App\Models\ActualShift;
use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GET /v1/stores/{store}/employees/{employeeId}/absences: the employee
 * profile's list of their absences at one store.
 */
class EmployeeAbsencesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/stores/03759-00001/employees/501/absences';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.auth_server.base_url' => 'http://auth.test',
            'services.auth_server.verify_path' => '/api/v1/auth/token/verify',
            'services.auth_server.service_name' => 'operations-system',
            'services.auth_server.call_token' => 'service-token',
        ]);

        Http::preventStrayRequests();
        Http::fake(['auth.test/*' => Http::response([
            'active' => true,
            'subject_type' => 'user',
            'user' => ['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com'],
            'roles' => ['Scheduling Handler'],
            'permissions' => [],
            'ext' => ['authorized' => true],
        ])]);

        User::query()->create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);

        foreach ([1 => '03759-00001', 2 => '03759-00002'] as $id => $number) {
            Store::query()->create(['id' => $id, 'store_number' => $number, 'name' => "Store {$id}", 'timezone' => 'America/Chicago']);
        }

        foreach ([501 => 'Marco', 502 => 'Sara'] as $id => $name) {
            Employee::query()->create(['id' => $id, 'first_name' => $name, 'last_name' => 'Test', 'active' => true, 'current_status' => 'hired']);

            foreach (['03759-00001' => 1, '03759-00002' => 2] as $number => $storeId) {
                EmployeeStore::query()->create(['employee_id' => $id, 'store_number' => $number, 'store_id' => $storeId, 'status' => 'hired', 'active' => true]);
            }
        }
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer 1|test-token', 'Accept' => 'application/json'];
    }

    private function absence(string $date, array $attributes = [], int $employeeId = 501, int $storeId = 1): ActualShift
    {
        return ActualShift::query()->create($attributes + [
            'store_id' => $storeId,
            'employee_id' => $employeeId,
            'shift_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'starts_at_utc' => "{$date} 14:00:00",
            'ends_at_utc' => "{$date} 22:00:00",
            'duration_minutes' => 480,
            'review_state' => 'absent',
            'time_variance' => 'matches',
        ]);
    }

    private function reasonId(string $name): int
    {
        return (int) AbsenceReason::query()->where('name', $name)->value('id');
    }

    public function test_it_lists_the_absences_newest_first_with_their_details(): void
    {
        $recorded = $this->absence('2026-08-04', [
            'absence_reason_id' => $this->reasonId('Sick'),
            'called_off_at' => '2026-08-04 11:00:00',
            'manager_note' => 'Flu',
            'reviewed_by_user_id' => 9,
        ]);
        $imported = $this->absence('2026-07-14', [
            'absence_reason_id' => $this->reasonId('Other'),
            'imported_debrief_id' => 9001,
            'manager_note' => 'Said he was ill',
        ]);
        $old = $this->absence('2026-03-02');

        $response = $this->getJson(self::URL, $this->headers())->assertOk();

        $this->assertSame([(string) $recorded->id, (string) $imported->id, (string) $old->id], array_column($response->json('data'), 'actual_shift_id'));

        $response->assertJsonPath('data.0', [
            'actual_shift_id' => (string) $recorded->id,
            'assignment_id' => null,
            'shift_date' => '2026-08-04',
            'starts_at_utc' => '2026-08-04T14:00:00+00:00',
            'ends_at_utc' => '2026-08-04T22:00:00+00:00',
            'absence_reason' => ['id' => (string) $this->reasonId('Sick'), 'name' => 'Sick'],
            'called_off_at' => '2026-08-04T11:00:00+00:00',
            'notice_minutes' => 180,
            'note' => 'Flu',
            'imported_debrief_id' => null,
            'recorded_by' => ['id' => '9', 'name' => 'Dana'],
        ]);

        // An imported debrief: nobody here recorded it, and no call time.
        $response->assertJsonPath('data.1.imported_debrief_id', 9001)
            ->assertJsonPath('data.1.recorded_by', null)
            ->assertJsonPath('data.1.absence_reason.name', 'Other')
            ->assertJsonPath('data.1.notice_minutes', null);

        // Recorded before reasons existed.
        $response->assertJsonPath('data.2.absence_reason', null);
    }

    public function test_only_this_employees_absences_at_this_store_that_are_absences(): void
    {
        $this->absence('2026-08-04');
        $this->absence('2026-08-05', [], 502);
        $this->absence('2026-08-06', [], 501, 2);
        $this->absence('2026-08-07', ['review_state' => 'worked']);
        $this->absence('2026-08-08')->delete();

        $this->getJson(self::URL, $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.shift_date', '2026-08-04');
    }

    public function test_the_range_is_optional_and_inclusive(): void
    {
        foreach (['2026-06-30', '2026-07-01', '2026-07-31', '2026-08-01'] as $date) {
            $this->absence($date);
        }

        $dates = fn (string $query) => array_column($this->getJson(self::URL.$query, $this->headers())->assertOk()->json('data'), 'shift_date');

        $this->assertCount(4, $dates(''));
        $this->assertSame(['2026-07-31', '2026-07-01'], $dates('?from=2026-07-01&to=2026-07-31'));
        $this->assertSame(['2026-08-01', '2026-07-31'], $dates('?from=2026-07-31'));
        $this->assertSame(['2026-07-01', '2026-06-30'], $dates('?to=2026-07-01'));
    }

    public function test_every_absence_is_returned_without_a_cap(): void
    {
        foreach (range(1, 150) as $day) {
            $this->absence(date('Y-m-d', strtotime("2026-01-01 +{$day} days")));
        }

        $this->getJson(self::URL, $this->headers())->assertOk()->assertJsonCount(150, 'data');
    }

    public function test_a_bad_range_an_unknown_employee_and_an_unknown_store_are_refused(): void
    {
        $this->getJson(self::URL.'?from=14/07/2026', $this->headers())->assertStatus(422);
        $this->getJson(self::URL.'?from=2026-08-02&to=2026-08-01', $this->headers())->assertStatus(422);
        $this->getJson('/api/v1/stores/03759-00001/employees/999/absences', $this->headers())->assertNotFound();
        $this->getJson('/api/v1/stores/99999-00000/employees/501/absences', $this->headers())->assertNotFound();
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_it_is_a_read_only_route(): void
    {
        $this->postJson(self::URL, [], $this->headers())->assertStatus(405);
    }
}
