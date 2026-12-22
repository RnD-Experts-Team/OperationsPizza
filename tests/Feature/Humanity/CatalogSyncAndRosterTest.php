<?php

namespace Tests\Feature\Humanity;

use App\Models\Employee;
use App\Models\EmployeeStore;
use App\Models\HumanityPosition;
use App\Services\Humanity\FakeHumanityClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogSyncAndRosterTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_sync_retires_a_position_humanity_no_longer_returns(): void
    {
        $humanity = app(FakeHumanityClient::class);
        $humanity->seedLocation('LOC1');
        $humanity->seedPosition('POS1', 'Assistant Manager - 3795-06', 'LOC1');

        HumanityPosition::query()->create([
            'humanity_position_id' => 'GONE',
            'humanity_location_id' => 'LOC1',
            'name' => 'Old position',
            'is_active' => true,
        ]);

        $this->artisan('humanity:sync-catalog --full')->assertSuccessful();

        $this->assertTrue(HumanityPosition::query()->where('humanity_position_id', 'POS1')->value('is_active'));
        $this->assertFalse(HumanityPosition::query()->where('humanity_position_id', 'GONE')->value('is_active'));
    }

    public function test_full_sync_never_treats_an_empty_answer_as_everything_deleted(): void
    {
        HumanityPosition::query()->create([
            'humanity_position_id' => 'KEEP',
            'humanity_location_id' => 'LOC1',
            'name' => 'Crew Member - 3795-06',
            'is_active' => true,
        ]);

        $this->artisan('humanity:sync-catalog --full')->assertSuccessful();

        $this->assertTrue(HumanityPosition::query()->where('humanity_position_id', 'KEEP')->value('is_active'));
    }

    public function test_active_at_store_leaves_out_someone_terminated_there_but_hired_elsewhere(): void
    {
        // Employee.active is true while ANY membership is, so a transfer or a
        // termination at one store must not leave them on that store's roster.
        Employee::query()->create(['id' => 1, 'first_name' => 'Ana', 'last_name' => 'A', 'active' => true, 'current_status' => 'hired']);
        EmployeeStore::query()->create(['employee_id' => 1, 'store_number' => '03795-00006', 'status' => 'terminated', 'active' => false]);
        EmployeeStore::query()->create(['employee_id' => 1, 'store_number' => '03795-00007', 'status' => 'hired', 'active' => true]);

        $this->assertSame([], Employee::query()->activeAtStore('03795-00006')->pluck('id')->all());
        $this->assertSame([1], Employee::query()->activeAtStore('03795-00007')->pluck('id')->all());
    }
}
