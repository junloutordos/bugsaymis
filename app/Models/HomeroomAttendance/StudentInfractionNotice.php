<?php

namespace App\Models\HomeroomAttendance;

use Illuminate\Database\Eloquent\Model;

class StudentInfractionNotice extends Model
{
    public $timestamps = false;

    protected $table = 'student_infraction_notices';

    protected $fillable = ['student_id', 'item_key', 'notified_at'];

    protected $casts = ['student_id' => 'integer', 'notified_at' => 'datetime'];
}
