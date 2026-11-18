<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Delivery extends Model
{
    protected $table = 'teacher_eval_deliveries';

    protected $fillable = ['period_id', 'recipient_id', 'kind', 'version', 'email_status', 'error', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime', 'version' => 'integer'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class, 'period_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
