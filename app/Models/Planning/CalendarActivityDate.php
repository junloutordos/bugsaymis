<?php

namespace App\Models\Planning;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarActivityDate extends Model
{
    protected $table = 'calendar_activity_dates';

    protected $fillable = ['calendar_activity_id', 'date'];

    protected $casts = ['date' => 'date:Y-m-d'];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(CalendarActivity::class, 'calendar_activity_id');
    }
}
