<?php

namespace App\Models\Seaap;

use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who still has to answer. Never holds a submitted answer. */
class Task extends Model
{
    protected $table = 'seaap_tasks';

    public $timestamps = false;

    protected $fillable = ['period_id', 'student_id', 'alp_program_cycle_id', 'adviser_id', 'status', 'acknowledged', 'draft', 'submitted_on'];

    protected $casts = ['draft' => 'array', 'acknowledged' => 'boolean', 'submitted_on' => 'date'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(AlpProgramCycle::class, 'alp_program_cycle_id');
    }

    public function adviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adviser_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
