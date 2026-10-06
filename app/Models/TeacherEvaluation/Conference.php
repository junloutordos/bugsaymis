<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Conference extends Model
{
    protected $table = 'teacher_eval_conferences';
    protected $fillable = [
        'period_id', 'teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by',
        'notes', 'teacher_ack_at', 'teacher_comment', 'last_reminded_on',
    ];
    protected $casts = [
        'scheduled_at' => 'datetime', 'held_at' => 'datetime', 'teacher_ack_at' => 'datetime', 'last_reminded_on' => 'date',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function auh(): BelongsTo { return $this->belongsTo(User::class, 'auh_id'); }
}
