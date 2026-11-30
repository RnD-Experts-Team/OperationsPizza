<?php

namespace Tests\Feature\Scheduling;

use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\HumanityLocation;
use App\Models\HumanityPosition;
use App\Models\HumanityPositionMap;
use App\Models\HumanitySyncLog;
use App\Models\OperationsOutboxEvent;
use App\Models\Shift;
use App\Models\Store;
use App\Services\Humanity\Exceptions\HumanityException;
use App\Services\Humanity\FakeHumanityClient;
use App\Services\Humanity\PendingShiftSyncService;
use App\Services\Scheduling\Exceptions\SchedulingException;
use App\Services\Scheduling\ShiftWriteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShiftWriteServiceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Employee $employee;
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

        HumanityLocation::query()->create([
            'store_id' => 1,
            'humanity_location_id' => 'LOC1',
            'name' => 'Downtown',
        ]);

        HumanityPosition::query()->create([
            'humanity_position_id' => 'POS1',
            'humanity_location_id' => 'LOC1',
            'name' => 'Kitchen',
        ]);

        HumanityPositionMap::query()->create([
            'store_id' => 1,
            'position_id' => null,
            'humanity_position_id' => 'POS1',
            'is_default' => true,
        ]);

        $this->employee = Employee::query()->create([
            'id' => 501,
            'first_name' => 'Marco',
            'last_name' => 'Rossi',
            'active' => true,
            'current_status' => 'hired',
            'humanity_employee_id' => '88213',
        ]);

        EmployeeStore::query()->create([
            'employee_id' => 501,
            'store_number' => '03759-00001',
            'store_id' => 1,
            'status' => 'hired',
            'active' => true,
        ]);

        $this->humanity = app(FakeHumanityClient::class);
        $this->humanity->seedLocation('LOC1');
        $this->humanity->seedPosition('POS1', 'Kitchen', 'LOC1');
        $this->humanity->seedEmployee('88213', ['eid' => '501']);

        config(['humanity.writes_enabled' => true]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'employee_id' => 501,
            'shift_date' => '2026-08-04',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'label' => 'Morning',
            'shift_type' => 'morning',
        ], $overrides);
    }

    private function publish(Shift $shift): Shift
    {
        $shift = Shift::withTrashed()->findOrFail($shift->id);

        app(PendingShiftSyncService::class)->publishOne($shift);

        return Shift::withTrashed()->findOrFail($shift->id);
    }

    public function test_a_new_shift_is_a_local_draft_until_published(): void
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload());

        // Nothing reaches Humanity while the week is being built.
        $this->assertCount(0, $this->humanity->shifts);
        $this->assertNull($shift->humanity_shift_id);
        $this->assertSame(Shift::SYNC_DRAFT, $shift->fresh()->sync_status);
        $this->assertSame('2026-08-04', $shift->shift_date->toDateString());
        $this->assertSame(480, $shift->duration_minutes);
        $this->assertSame('POS1', $shift->humanity_position_id);
        $this->assertSame(Shift::ORIGIN_OPERATIONS, $shift->origin);
        $this->assertSame(501, $shift->assignments->first()->employee_id);

        $published = $this->publish($shift);

        $this->assertCount(1, $this->humanity->shifts);
        // PHP coerces numeric array keys to int, so compare as strings.
        $this->assertSame((string) array_key_first($this->humanity->shifts), $published->humanity_shift_id);
        $this->assertSame(['88213'], $this->humanity->shifts[$published->humanity_shift_id]->employeeIds);
        $this->assertSame(Shift::SYNC_SYNCED, $published->sync_status);
        $this->assertNotNull($published->humanity_hash);
    }

    public function test_a_failed_publish_parks_the_shift_and_keeps_it(): void
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload());

        $this->humanity->failNext('createShift');

        try {
            $this->publish($shift);
            $this->fail('Expected the Humanity failure to propagate.');
        } catch (HumanityException) {
            // expected: the bulk item shows as failed and can be retried
        }

        $this->assertSame(Shift::SYNC_PARKED, $shift->fresh()->sync_status);
        $this->assertNull($shift->fresh()->humanity_shift_id);

        $log = HumanitySyncLog::sole();
        $this->assertSame('failed', $log->status);
        $this->assertNotNull($log->error_message);

        // Publishing again is the retry.
        $this->assertSame(Shift::SYNC_SYNCED, $this->publish($shift)->sync_status);
        $this->assertCount(1, $this->humanity->shifts);
    }

    public function test_a_write_records_an_outbox_event_and_the_publish_a_sync_log(): void
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload());

        $event = OperationsOutboxEvent::sole();
        $this->assertSame('operations.v1.shift.created', $event->subject);
        $this->assertNull($event->published_at);
        $this->assertSame(0, HumanitySyncLog::count());

        $this->publish($shift);

        $log = HumanitySyncLog::sole();
        $this->assertSame('succeeded', $log->status);
        $this->assertSame('create', $log->operation);
        $this->assertSame('shift', $log->entity_type);
        $this->assertNotNull($log->humanity_id);
    }

    public function test_an_overnight_shift_is_stored_with_the_correct_utc_span(): void
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload([
            'start_time' => '22:00',
            'end_time' => '02:00',
        ]));

        $this->assertTrue($shift->crosses_midnight);
        $this->assertSame(240, $shift->duration_minutes);
        // shift_date stays the START date.
        $this->assertSame('2026-08-04', $shift->shift_date->toDateString());
        $this->assertSame('2026-08-05 07:00:00', $shift->ends_at_utc->toDateTimeString());
    }

    public function test_a_shift_ending_at_midnight_is_not_zero_length(): void
    {
        // The store closes at 00:00, so this is the ordinary closing shift.
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload([
            'start_time' => '17:00',
            'end_time' => '00:00',
        ]));

        $this->assertSame(420, $shift->duration_minutes);
        $this->assertTrue($shift->crosses_midnight);
    }

    public function test_an_overlapping_shift_is_rejected(): void
    {
        app(ShiftWriteService::class)->create($this->store, $this->payload());

        try {
            app(ShiftWriteService::class)->create($this->store, $this->payload([
                'start_time' => '16:00',
                'end_time' => '20:00',
            ]));
            $this->fail('Expected a conflict.');
        } catch (SchedulingException $e) {
            $this->assertSame('SHIFT_CONFLICT', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        $this->assertSame(1, Shift::count());
    }

    public function test_an_overnight_conflict_is_detected_across_the_date_boundary(): void
    {
        app(ShiftWriteService::class)->create($this->store, $this->payload([
            'start_time' => '22:00',
            'end_time' => '06:00',
        ]));

        // Next calendar day, but the same real hours. Wall-clock comparison
        // (what the frontend does) would miss this entirely.
        $this->expectException(SchedulingException::class);

        app(ShiftWriteService::class)->create($this->store, $this->payload([
            'shift_date' => '2026-08-05',
            'start_time' => '02:00',
            'end_time' => '09:00',
        ]));
    }

    public function test_force_overrides_a_conflict(): void
    {
        app(ShiftWriteService::class)->create($this->store, $this->payload());

        app(ShiftWriteService::class)->create($this->store, $this->payload([
            'start_time' => '16:00',
            'end_time' => '20:00',
            'force' => true,
        ]));

        $this->assertSame(2, Shift::count());
    }

    public function test_an_unmapped_store_fails_before_calling_humanity(): void
    {
        HumanityLocation::query()->delete();

        try {
            app(ShiftWriteService::class)->create($this->store, $this->payload());
            $this->fail('Expected STORE_NOT_MAPPED.');
        } catch (SchedulingException $e) {
            $this->assertSame('STORE_NOT_MAPPED', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        $this->assertCount(0, $this->humanity->shifts);
    }

    public function test_an_employee_from_another_store_is_rejected(): void
    {
        EmployeeStore::query()->where('employee_id', 501)->update(['store_number' => 'OTHER']);

        $this->expectException(SchedulingException::class);

        app(ShiftWriteService::class)->create($this->store, $this->payload());
    }

    public function test_an_edit_waits_for_the_next_publish(): void
    {
        $shift = $this->publish(app(ShiftWriteService::class)->create($this->store, $this->payload()));
        $humanityId = $shift->humanity_shift_id;

        $updated = app(ShiftWriteService::class)->update($this->store, $shift, [
            'start_time' => '10:00',
            'end_time' => '18:00',
        ]);

        $this->assertSame('10:00:00', $updated->start_time);
        $this->assertSame(480, $updated->duration_minutes);
        $this->assertSame(Shift::SYNC_DRAFT, $updated->sync_status);
        // Employees still see what was published.
        $this->assertSame('09:00', $this->humanity->shifts[$humanityId]->startTime);

        $republished = $this->publish($updated);

        // Same Humanity shift, moved: not a delete and recreate.
        $this->assertSame($humanityId, $republished->humanity_shift_id);
        $this->assertSame('10:00', $this->humanity->shifts[$humanityId]->startTime);
        $this->assertSame(Shift::SYNC_SYNCED, $republished->sync_status);
    }

    public function test_a_reassignment_moves_the_staffing_in_humanity_on_publish(): void
    {
        Employee::query()->create([
            'id' => 502,
            'first_name' => 'Lina',
            'last_name' => 'Haddad',
            'active' => true,
            'current_status' => 'hired',
            'humanity_employee_id' => '88214',
        ]);
        EmployeeStore::query()->create([
            'employee_id' => 502,
            'store_number' => '03759-00001',
            'store_id' => 1,
            'status' => 'hired',
            'active' => true,
        ]);
        $this->humanity->seedEmployee('88214', ['eid' => '502']);

        $shift = $this->publish(app(ShiftWriteService::class)->create($this->store, $this->payload()));

        $moved = app(ShiftWriteService::class)->update($this->store, $shift, ['employee_id' => 502]);
        $this->assertSame(['88213'], $this->humanity->shifts[$shift->humanity_shift_id]->employeeIds);

        $this->publish($moved);

        // updateShift leaves staffing alone in Humanity, so the publish has to
        // unassign and assign on its own.
        $this->assertSame(['88214'], $this->humanity->shifts[$shift->humanity_shift_id]->employeeIds);
    }

    public function test_deleting_a_published_shift_waits_for_the_next_publish(): void
    {
        $shift = $this->publish(app(ShiftWriteService::class)->create($this->store, $this->payload()));

        app(ShiftWriteService::class)->delete($this->store, $shift);

        $this->assertSame(0, Shift::count());
        $this->assertSame(Shift::SYNC_DRAFT, Shift::withTrashed()->sole()->sync_status);
        $this->assertCount(1, $this->humanity->shifts);

        $this->publish($shift);

        $this->assertCount(0, $this->humanity->shifts);
        $this->assertSame(Shift::SYNC_SYNCED, Shift::withTrashed()->sole()->sync_status);
    }

    public function test_deleting_a_never_published_shift_owes_humanity_nothing(): void
    {
        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload());

        app(ShiftWriteService::class)->delete($this->store, $shift);

        $this->assertSame(Shift::SYNC_SYNCED, Shift::withTrashed()->sole()->sync_status);
        $this->assertCount(0, $this->humanity->shifts);
        $this->assertSame(0, HumanitySyncLog::count());
    }

    public function test_a_failed_remote_delete_keeps_the_shift_owed(): void
    {
        $shift = $this->publish(app(ShiftWriteService::class)->create($this->store, $this->payload()));

        app(ShiftWriteService::class)->delete($this->store, $shift);

        $this->humanity->failNext('deleteShift');

        try {
            $this->publish($shift);
            $this->fail('Expected the delete to propagate.');
        } catch (HumanityException) {
            // expected
        }

        // Still live for employees, and still flagged, so the next publish
        // tries again rather than forgetting it.
        $this->assertCount(1, $this->humanity->shifts);
        $this->assertSame(Shift::SYNC_PARKED, Shift::withTrashed()->sole()->sync_status);
    }

    public function test_publishing_is_refused_while_the_write_flag_is_off(): void
    {
        // The guard that stops anyone touching live Humanity data before the
        // employee backfill has run. Building a draft week is still fine.
        config(['humanity.writes_enabled' => false]);

        $shift = app(ShiftWriteService::class)->create($this->store, $this->payload());

        $this->expectException(HumanityException::class);

        $this->publish($shift);
    }
}
