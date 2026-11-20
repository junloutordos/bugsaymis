<?php

namespace App\Mail;

use App\Models\ALP\AlpMembership;
use Illuminate\Mail\Mailable;

class AlpClassListReminderMail extends Mailable
{
    public function __construct(public AlpMembership $membership) {}

    public function build(): static
    {
        return $this->subject('Please sign your ALP class list')
            ->view('emails.alp_class_list_reminder')
            ->with([
                'student' => $this->membership->student,
                'program' => $this->membership->cycle?->program?->name ?? 'your ALP',
                'url' => url('/student-portal/alp'),
            ]);
    }
}
