<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A Humanity shift can hold several employees, so assignment is its own row.
 * The API flattens this back out: GET /schedule/week returns one item per
 * assignment, which is what the one-card-per-employee grid expects.
 */
class ShiftAssignment extends Model
{
    use SoftDeletes;

    /** Working the shift. The only status the schedule's hours, cost and conflicts count. */
    public const STATUS_ASSIGNED = 'assigned';
    /** Called off. Kept, with its absence, so the call-off survives the shift being covered. */
    public const STATUS_RELEASED = 'released';

    protected $fillable = ['shift_id', 'employee_id', 'humanity_employee_id', 'status', 'covers_assignment_id'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The called-off assignment this one covers, when it is a cover. */
    public function covers(): BelongsTo
    {
        return $this->belongsTo(self::class, 'covers_assignment_id');
    }

    public function actualShift(): HasOne
    {
        return $this->hasOne(ActualShift::class);
    }
}
