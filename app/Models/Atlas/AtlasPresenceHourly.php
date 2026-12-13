<?php

namespace App\Models\Atlas;

use Illuminate\Database\Eloquent\Model;

/** Hourly peaks of who was on Atlas, by place and device. Counts only: no user or session ids. */
class AtlasPresenceHourly extends Model
{
    protected $table = 'atlas_presence_hourly';

    public $timestamps = false;

    protected $fillable = ['hour_bucket', 'place_key', 'place_label', 'lat', 'lon', 'campus', 'audience', 'device', 'os', 'peak_sessions', 'peak_people'];

    protected $casts = [
        'hour_bucket' => 'datetime',
        'lat' => 'float',
        'lon' => 'float',
        'campus' => 'boolean',
        'peak_sessions' => 'integer',
        'peak_people' => 'integer',
    ];
}
