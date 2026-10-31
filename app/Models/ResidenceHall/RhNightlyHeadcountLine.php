<?php

namespace App\Models\ResidenceHall;

use Illuminate\Database\Eloquent\Model;

class RhNightlyHeadcountLine extends Model
{
    protected $table = 'rh_nightly_headcount_lines';

    protected $fillable = [
        'rh_nightly_record_id', 'rh_intern_id', 'student_id', 'student_name', 'grade_section',
        'room_number', 'is_present', 'remarks', 'leave_pass_id',
    ];

    protected function casts(): array
    {
        return ['is_present' => 'boolean'];
    }
}
