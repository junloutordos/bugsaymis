<?php

namespace App\Services\Meetings;

class MeetingQuotaException extends \RuntimeException
{
    /** @param string $reason per_meeting | user_quota | campus_quota */
    public function __construct(public string $reason, string $message)
    {
        parent::__construct($message);
    }
}
