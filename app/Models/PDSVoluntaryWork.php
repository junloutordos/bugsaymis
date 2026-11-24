<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PDSVoluntaryWork extends Model
{
    protected $table = 'pds_voluntary_work';

    protected $fillable = [
        'pds_id',
        'organization',
        'from_date',
        'to_date',
        'hours',
        'nature_of_work',
        'to_present',
    ];

    protected $casts = [
        'hours' => 'integer',
        'to_present' => 'boolean',
    ];

    public function pds()
    {
        return $this->belongsTo(PDS::class);
    }
}
