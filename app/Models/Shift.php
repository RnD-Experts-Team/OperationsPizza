<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A planned shift, and its mirror of Humanity.
 *
 * Managers build the week HERE. Every create, edit and delete is saved locally
 * as `draft` and nothing reaches Humanity until the week is published
 * (PublishedScheduleService), which pushes the week's drafts one by one. So
 * employees never see a half-built week, and building one costs no Humanity
 * calls.
 *
 * Once a shift has been pushed it is `synced`, and Humanity is the source of
 * truth for it again: the reconciler imports shifts made in Humanity's own UI
 * and follows edits made there — except on rows still owed to Humanity
 * (draft, pending, parked), where the local row is the newer intent.
 *
 * `pending` is a published shift a Humanity throttle stopped us writing; it is
 * carried later by humanity:sync-pending-shifts. `parked` is one that failed
 * for a reason waiting will not fix.
 */
class Shift extends Model
{
    use SoftDeletes;

    public const ORIGIN_OPERATIONS = 'operations';
    public const ORIGIN_HUMANITY = 'humanity';
    public const ORIGIN_RECONCILER = 'reconciler';

    /** Saved here only — not published yet, so Humanity does not have this version. */
    public const SYNC_DRAFT = 'draft';
    /** Humanity has this shift as we last wrote it. */
    public const SYNC_SYNCED = 'synced';
    /** Written locally, still owed to Humanity. */
    public const SYNC_PENDING = 'pending';
    /** Retries exhausted; a human has to look at it. */
    public const SYNC_PARKED = 'parked';

    protected $fillable = [
        'store_id',
        'humanity_location_id',
        'humanity_position_id',
        'humanity_shift_id',
        'shift_date',
        'start_time',
        'end_time',
        'starts_at_utc',
        'ends_at_utc',
        'duration_minutes',
        'crosses_midnight',
        'label',
        'shift_type',
        'note',
        'slots',
        'is_published',
        'origin',
        'recurring_group_id',
        'created_by_user_id',
        'humanity_updated_at',
        'humanity_hash',
        'last_reconciled_at',
        'sync_status',
        'sync_attempts',
        'sync_next_attempt_at',
        'sync_last_error',
        'sync_parked_at',
    ];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'starts_at_utc' => 'datetime',
            'ends_at_utc' => 'datetime',
            'duration_minutes' => 'integer',
            'crosses_midnight' => 'boolean',
            'slots' => 'integer',
            'is_published' => 'boolean',
            'humanity_updated_at' => 'datetime',
            'last_reconciled_at' => 'datetime',
            'sync_attempts' => 'integer',
            'sync_next_attempt_at' => 'datetime',
            'sync_parked_at' => 'datetime',
        ];
    }

    /** Owed to Humanity — not published yet, waiting for a retry, or parked for a human. */
    public function isAwaitingHumanitySync(): bool
    {
        return in_array($this->sync_status, [self::SYNC_DRAFT, self::SYNC_PENDING, self::SYNC_PARKED], true);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ShiftAssignment::class);
    }

    /**
     * Overlap is always computed on UTC instants. Wall-clock comparison silently
     * misses a 22:00→02:00 shift colliding with the next day's 01:00→09:00.
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): Builder
    {
        return $query->where('starts_at_utc', '<', $to)
            ->where('ends_at_utc', '>', $from);
    }

    public function scopeForStore(Builder $query, int $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    /**
     * Shifts that START inside the window (inclusive of both ends).
     *
     * whereDate(), not whereBetween(): Laravel's `date` cast writes
     * "Y-m-d H:i:s", which MySQL truncates into a real DATE but SQLite stores
     * verbatim — so a plain string comparison would treat
     * "2026-08-10 00:00:00" as greater than "2026-08-10" and silently drop the
     * last day of every week.
     */
    public function scopeInDateRange(Builder $query, string $from, string $to): Builder
    {
        return $query->whereDate('shift_date', '>=', $from)
            ->whereDate('shift_date', '<=', $to);
    }
}
