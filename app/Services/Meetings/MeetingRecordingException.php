<?php

namespace App\Services\Meetings;

class MeetingRecordingException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
