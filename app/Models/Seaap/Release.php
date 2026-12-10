<?php

namespace App\Models\Seaap;

use App\Models\ALP\AlpProgramCycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A club's result made visible to its adviser. */
class Release extends Model
{
    protected $table = 'seaap_releases';

    public $timestamps = false;

    protected $fillable = ['period_id', 'alp_program_cycle_id', 'adviser_id', 'released_by', 'released_at'];

    protected $casts = ['released_at' => 'datetime'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
