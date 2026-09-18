<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HazardExposureNote extends Model
{
    protected $table = 'hazard_exposure_notes';

    protected $fillable = [
        'user_id',
        'period_from',
        'period_to',
        'note',
        'is_reclassification_pending',
        'updated_by',
    ];

    protected $casts = [
        'period_from'                  => 'date:Y-m-d',
        'period_to'                    => 'date:Y-m-d',
        'is_reclassification_pending'  => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
