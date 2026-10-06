<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Filing extends Model
{
    protected $table = 'teacher_eval_filings';
    protected $fillable = [
        'period_id', 'file_code', 'filed_at', 'filed_by', 'incomplete_count', 'version',
        'packet_s3_key', 'scan_s3_key', 'hr_notified_at', 'hr_recipient_count',
    ];
    protected $casts = ['filed_at' => 'datetime', 'hr_notified_at' => 'datetime'];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function filer(): BelongsTo { return $this->belongsTo(User::class, 'filed_by'); }
}
