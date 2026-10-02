<?php

namespace App\Services\StudentAttendance;

use App\Models\StudentCredential;

/** Thin student-facing wrapper over FcmService — students store their token on student_credentials. */
class StudentPushService
{
    public function __construct(private FcmService $fcm)
    {
    }

    /** @return bool false when the student has no registered device token or the send failed */
    public function send(int $studentId, string $title, string $body, array $data = []): bool
    {
        $token = StudentCredential::where('student_id', $studentId)->value('fcm_device_token');
        if (! $token) {
            return false;
        }

        return $this->fcm->send($token, $title, $body, array_map('strval', $data));
    }
}
