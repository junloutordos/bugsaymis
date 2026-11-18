<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LateGrant extends Model
{
    protected $table = 'teacher_eval_late_grants';
    protected $fillable = ['period_id', 'student_id', 'granted_by', 'reason', 'expires_at', 'revoked_at', 'revoked_by'];
    protected $casts = ['student_id' => 'integer', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function grantedBy(): BelongsTo { return $this->belongsTo(User::class, 'granted_by'); }

    /** Not revoked and not yet expired. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
