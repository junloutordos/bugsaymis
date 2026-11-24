<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PDSWorkExperience extends Model
{
    protected $table = 'pds_work_experience';

    protected $fillable = [
        'pds_id',
        'from_date',
        'to_date',
        'position',
        'agency',
        'appointment_status',
        'government_service',
        'to_present',
        'monthly_salary',
        'salary_grade',
        'salary_step',
    ];

    protected $casts = [
        'to_present' => 'boolean',
        'monthly_salary' => 'decimal:2',
    ];

    public function pds()
    {
        return $this->belongsTo(PDS::class);
    }
}
