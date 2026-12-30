<?php

namespace Tests\Feature\Tcp;

use App\Services\Tcp\TcpHttpClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TCP reads every time as local wall clock, and the app runs in UTC. A clock-out
 * at 10:06 PM was asked about as 3 AM the next day and so never came back, while
 * the nightly pass had already run at 10 PM.
 */
class TcpSyncTimezoneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'operations.default_timezone' => 'America/New_York',
            'tcp.client_id' => 'id',
            'tcp.client_secret' => 'secret',
            'tcp.api_key' => 'key',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*' => Http::response(['data' => []]),
        ]);
    }

    public function test_changes_are_asked_for_in_local_time(): void
    {
        $since = CarbonImmutable::parse('2026-12-30 02:50:00', 'UTC');
        $client = app(TcpHttpClient::class);

        $client->listCalculationChanges($since);
        $client->listWorkSegments(
            CarbonImmutable::parse('2026-12-29 00:00', 'America/Chicago'),
            CarbonImmutable::parse('2026-12-30 23:59', 'America/Chicago'),
            ['501'],
            $since,
        );

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'calculationchanges')
            && $r['sinceLastDateTime'] === '2026-12-29T21:50:00');

        // The date window is a store's own wall clock already, and stays as given.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'worksegments')
            && $r['updatedOnStart'] === '2026-12-29T21:50:00'
            && $r['startDate'] === '2026-12-29T00:00:00');
    }

    public function test_the_nightly_pass_runs_after_closing_not_mid_shift(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'tcp:reconcile-worksegments'));

        // 03:00 UTC is 9 or 10 PM in the stores.
        $this->travelTo('2026-12-30 03:00:00');
        $this->assertFalse($event->isDue($this->app));

        $this->travelTo(CarbonImmutable::parse('2026-12-30 03:00:00', $event->timezone));
        $this->assertTrue($event->isDue($this->app));
    }
}
