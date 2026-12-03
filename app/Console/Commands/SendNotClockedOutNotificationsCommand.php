<?php

namespace App\Console\Commands;

use App\Jobs\PublishOutboxEventJob;
use App\Models\TcpWorkSegment;
use App\Services\OperationsEvents\OperationsEventFactory;
use App\Services\OperationsEvents\OperationsOutboxService;
use App\Services\Scheduling\StoreTimezoneResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SendNotClockedOutNotificationsCommand extends Command
{
    /** Grace after the planned end before it counts as forgotten. */
    private const MINUTES_AFTER_SHIFT_END = 30;

    /** With no plan to measure against, a punch this long is too long. */
    private const HOURS_WITHOUT_PLAN = 10;

    /** Older punches are stale news and are let go, not announced late. */
    private const HOURS_LOOKBACK = 24;

    protected $signature = 'clock:notify-not-clocked-out';

    protected $description = 'Tell each store\'s Store Managers who hasn\'t clocked out after their shift';

    public function handle(StoreTimezoneResolver $timezones): int
    {
        $now = now();

        // Open punches from the last day only: one indexed read per store, and
        // the same "let it go" cut-off the maintenance notifications use.
        $due = TcpWorkSegment::query()
            ->open()
            ->whereNull('clock_out_notified_at')
            ->where('starts_at_utc', '>', $now->copy()->subHours(self::HOURS_LOOKBACK))
            ->with(['employee', 'store', 'actualShift.assignment.shift'])
            ->orderBy('starts_at_utc')
            ->get()
            ->filter(fn (TcpWorkSegment $segment) => $this->isDue($segment, $now))
            ->groupBy('store_id');

        foreach ($due as $segments) {
            $store = $segments->first()->store;
            $storeNumber = $store->store_number;
            $timezone = $timezones->for($store);

            $lines = $segments
                ->map(fn (TcpWorkSegment $segment) => $this->bodyLine($segment, $timezone, $now))
                ->values()
                ->all();

            if (count($lines) > 4) {
                $lines = [...array_slice($lines, 0, 3), 'and ' . (count($lines) - 3) . ' more'];
            }

            $title = $segments->count() === 1
                ? $this->employeeName($segments->first()) . " hasn't clocked out at Store {$storeNumber}"
                : "{$segments->count()} employees haven't clocked out at Store {$storeNumber}";

            DB::transaction(function () use ($segments, $storeNumber, $title, $lines, $now) {
                $this->recordEvent($this->notificationSubject(), [
                    'channels' => ['web'],
                    'roles' => ['Store Manager'],
                    'stores' => [$storeNumber],
                    'payload' => [
                        'type' => 'employee_not_clocked_out',
                        'title' => $title,
                        'body' => implode(' · ', $lines),
                        'action_url' => "/dashboard/scheduling?store={$storeNumber}",
                    ],
                ]);

                TcpWorkSegment::query()->whereKey($segments->modelKeys())->toBase()
                    ->update(['clock_out_notified_at' => $now]);
            });
        }

        return self::SUCCESS;
    }

    /**
     * The planned end decides when there is one. A linked shift that ended
     * before the punch began (a call-in against yesterday's plan) says nothing
     * about this punch, so it falls back to how long it has been open.
     */
    private function isDue(TcpWorkSegment $segment, Carbon $now): bool
    {
        $plannedEnd = $this->plannedEnd($segment);

        return $plannedEnd !== null
            ? $now->gte($plannedEnd->copy()->addMinutes(self::MINUTES_AFTER_SHIFT_END))
            : $now->gte($segment->starts_at_utc->copy()->addHours(self::HOURS_WITHOUT_PLAN));
    }

    private function plannedEnd(TcpWorkSegment $segment): ?Carbon
    {
        $end = $segment->actualShift?->assignment?->shift?->ends_at_utc;

        return $end !== null && $end->gt($segment->starts_at_utc) ? $end : null;
    }

    private function bodyLine(TcpWorkSegment $segment, string $timezone, Carbon $now): string
    {
        $plannedEnd = $this->plannedEnd($segment);

        if ($plannedEnd !== null) {
            return $this->employeeName($segment) . ': shift ended ' . $plannedEnd->copy()->setTimezone($timezone)->format('g:i A');
        }

        $minutes = (int) $segment->starts_at_utc->diffInMinutes($now);

        return $this->employeeName($segment) . ': on the clock since '
            . $segment->starts_at_utc->copy()->setTimezone($timezone)->format('g:i A')
            . ' (' . intdiv($minutes, 60) . 'h ' . $minutes % 60 . 'm)';
    }

    private function employeeName(TcpWorkSegment $segment): string
    {
        // A punch can arrive before its employee is linked; one missing name
        // must not stop the whole run.
        return trim("{$segment->employee?->first_name} {$segment->employee?->last_name}") ?: 'An employee';
    }

    private function recordEvent(string $subject, array $data): void
    {
        $factory = app(OperationsEventFactory::class);
        $outbox = app(OperationsOutboxService::class);

        $envelope = $factory->make($subject, $data);
        $row = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }

    private function notificationSubject(): string
    {
        return 'notifications.v1.notification.role.send';
    }
}
