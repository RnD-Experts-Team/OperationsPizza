<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreShiftPreset extends Model
{
    protected $fillable = ['store_id', 'label', 'start_time', 'end_time'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
