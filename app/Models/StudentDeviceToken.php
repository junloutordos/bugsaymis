<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentDeviceToken extends Model
{
    protected $table = 'student_device_tokens';

    protected $fillable = ['student_id', 'fcm_token'];

    protected $casts = ['student_id' => 'integer'];

    /** The student's FCM token: this table first, then the legacy student_credentials token. */
    public static function forStudent(int $studentId): ?string
    {
        return static::where('student_id', $studentId)->value('fcm_token')
            ?: (StudentCredential::where('student_id', $studentId)->value('fcm_device_token') ?: null);
    }
}
