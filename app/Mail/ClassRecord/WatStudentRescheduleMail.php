<?php

namespace App\Mail\ClassRecord;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Student notice for one rescheduled assessment: requested (pending approval), confirmed, or declined.
 * Sent from NotifyWatRescheduleStudentsJob. The view escapes every string.
 */
class WatStudentRescheduleMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $phase,
        public readonly string $firstName,
        public readonly string $sectionLabel,
        public readonly string $subjectName,
        public readonly string $title,
        public readonly ?string $teacherName,
        public readonly string $fromLabel,
        public readonly string $toLabel,
        public readonly string $reason,
    ) {}

    public function envelope(): Envelope
    {
        $prefix = match ($this->phase) {
            'requested' => 'Pending approval: possible new date for',
            'confirmed' => 'New date confirmed for',
            default => 'No change to',
        };

        return new Envelope(subject: "{$prefix} {$this->subjectName} — {$this->title}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.wat-student-reschedule');
    }
}
