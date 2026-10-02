<?php

namespace App\Services\StudentAttendance;

use App\Models\StudentDeviceToken;

/** Thin student-facing wrapper over FcmService — students' tokens live in student_device_tokens (credential token as fallback). */
class StudentPushService
{
    public function __construct(private FcmService $fcm)
    {
    }

    /** @return bool false when the student has no registered device token or the send failed */
    public function send(int $studentId, string $title, string $body, array $data = []): bool
    {
        $token = StudentDeviceToken::forStudent($studentId);
        if (! $token) {
            return false;
        }

        return $this->fcm->send($token, $title, $body, array_map('strval', $data));
    }
}
