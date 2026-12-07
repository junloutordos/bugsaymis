<?php

namespace App\Models\Atlas;

use Illuminate\Database\Eloquent\Model;

class AtlasCostDaily extends Model
{
    protected $table = 'atlas_cost_daily';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'usage_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
        'fetched_at' => 'datetime',
    ];
}
