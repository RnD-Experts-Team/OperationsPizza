<?php

namespace Tests\Feature\Api;

use App\Models\Store;
use App\Models\StoreShiftPreset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShiftPresetApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/stores/03759-00001/shift-presets';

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
        Http::fake([
            'auth.test/*' => Http::response([
                'active' => true,
                'subject_type' => 'user',
                'user' => ['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com'],
                'roles' => ['Store Manager'],
                'permissions' => [],
                'ext' => ['authorized' => true],
            ]),
        ]);

        User::query()->create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);

        Store::query()->create(['id' => 1, 'store_number' => '03759-00001', 'name' => 'Downtown', 'timezone' => 'America/Chicago']);
        Store::query()->create(['id' => 2, 'store_number' => '03759-00002', 'name' => 'Uptown', 'timezone' => 'America/Chicago']);
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer 1|test-token', 'Accept' => 'application/json'];
    }

    private function save(array $body, string $base = self::BASE)
    {
        return $this->postJson($base, $body, $this->headers());
    }

    public function test_the_list_is_ordered_by_start_time_then_label_and_shows_hours_and_minutes(): void
    {
        $this->save(['label' => 'Night', 'start_time' => '22:00', 'end_time' => '02:00'])->assertCreated();
        $this->save(['label' => 'Split PM', 'start_time' => '17:00', 'end_time' => '21:00'])->assertCreated();
        $this->save(['label' => 'Opening', 'start_time' => '10:00', 'end_time' => '15:00'])->assertCreated();
        $this->save(['label' => 'Morning', 'start_time' => '10:00', 'end_time' => '14:00'])->assertCreated();
        $this->save(['label' => 'Elsewhere', 'start_time' => '06:00', 'end_time' => '09:00'], '/api/v1/stores/03759-00002/shift-presets')->assertCreated();

        $response = $this->getJson(self::BASE, $this->headers())->assertOk();

        $this->assertSame(['Morning', 'Opening', 'Split PM', 'Night'], array_column($response->json('data'), 'label'));
        $this->assertSame(
            ['id', 'label', 'start_time', 'end_time'],
            array_keys($response->json('data.0'))
        );
        $this->assertSame('10:00', $response->json('data.0.start_time'));
        $this->assertSame('14:00', $response->json('data.0.end_time'));
    }

    public function test_a_new_label_is_created(): void
    {
        $this->save(['label' => '  Morning  ', 'start_time' => '10:00', 'end_time' => '15:00'])
            ->assertCreated()
            ->assertJsonPath('data.label', 'Morning')
            ->assertJsonPath('data.start_time', '10:00')
            ->assertJsonPath('data.end_time', '15:00');

        $this->assertSame(1, StoreShiftPreset::query()->where('store_id', 1)->count());
    }

    public function test_saving_an_existing_label_replaces_its_times(): void
    {
        $id = $this->save(['label' => 'Morning', 'start_time' => '10:00', 'end_time' => '15:00'])->assertCreated()->json('data.id');

        $this->save(['label' => 'Morning', 'start_time' => '09:30', 'end_time' => '14:30'])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.start_time', '09:30')
            ->assertJsonPath('data.end_time', '14:30');

        $this->assertSame(1, StoreShiftPreset::query()->where('store_id', 1)->count());
    }

    public function test_a_shift_that_crosses_midnight_is_allowed(): void
    {
        $this->save(['label' => 'Night', 'start_time' => '22:00', 'end_time' => '02:00'])->assertCreated();
    }

    public function test_bad_input_is_rejected(): void
    {
        $this->save(['label' => 'Morning', 'start_time' => '25:00', 'end_time' => '15:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('start_time');

        $this->save(['label' => 'Morning', 'start_time' => '10:00', 'end_time' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('end_time');

        $this->save(['start_time' => '10:00', 'end_time' => '15:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');

        $this->save(['label' => '   ', 'start_time' => '10:00', 'end_time' => '15:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');

        $this->save(['label' => str_repeat('a', 61), 'start_time' => '10:00', 'end_time' => '15:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('label');

        $this->assertSame(0, StoreShiftPreset::query()->count());
    }

    public function test_a_preset_can_be_deleted(): void
    {
        $id = $this->save(['label' => 'Morning', 'start_time' => '10:00', 'end_time' => '15:00'])->json('data.id');

        $this->deleteJson(self::BASE . "/{$id}", [], $this->headers())->assertNoContent();

        $this->assertNull(StoreShiftPreset::query()->find($id));
    }

    public function test_another_stores_preset_cannot_be_deleted(): void
    {
        $id = $this->save(['label' => 'Morning', 'start_time' => '10:00', 'end_time' => '15:00'], '/api/v1/stores/03759-00002/shift-presets')->json('data.id');

        $this->deleteJson(self::BASE . "/{$id}", [], $this->headers())->assertNotFound();

        $this->assertNotNull(StoreShiftPreset::query()->find($id));
    }
}
