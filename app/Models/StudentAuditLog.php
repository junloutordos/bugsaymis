<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only trail of what students (Student Portal) and students/parents
 * (AtlasGo) did. Rows are never edited or deleted — there is no purge job.
 */
class StudentAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_type', 'actor_id', 'actor_name', 'actor_email', 'pisaysystem_id', 'impersonator_id', 'impersonation_session_id',
        'channel', 'category', 'action', 'outcome', 'auditable_type', 'auditable_id',
        'old_values', 'new_values', 'http_method', 'status_code',
        'ip_address', 'user_agent', 'url', 'app_version',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    /** The Administrator who was viewing the portal as this student (null for the student's own actions). */
    public function impersonator()
    {
        return $this->belongsTo(User::class, 'impersonator_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Student audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Student audit logs cannot be deleted.'));
    }
}
