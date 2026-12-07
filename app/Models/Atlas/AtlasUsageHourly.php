<?php

namespace App\Models\Atlas;

use Illuminate\Database\Eloquent\Model;

class AtlasUsageHourly extends Model
{
    protected $table = 'atlas_usage_hourly';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'hour_bucket' => 'datetime',
    ];
}
