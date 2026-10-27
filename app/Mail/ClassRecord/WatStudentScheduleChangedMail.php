<?php

namespace App\Mail\ClassRecord;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Your assessment schedule changed" — sent from NotifyWatScheduleChangedStudentsJob when a week students
 * were already told about is returned, edited and approved again. Lists only what moved, was added or was
 * removed among the student's own assessments; never the teacher's reasons or any scores.
 * The view escapes every string.
 */
class WatStudentScheduleChangedMail extends Mailable
{
    use Queueable;

    /** @param  array<int, array{kind: string, subject: string, title: string, from: string|null, to: string|null}>  $changes */
    public function __construct(
        public readonly string $firstName,
        public readonly string $sectionLabel,
        public readonly string $weekRange,
        public readonly array $changes,
        public readonly ?string $coordinatorName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Schedule updated for {$this->weekRange} — {$this->sectionLabel}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.wat-student-schedule-changed');
    }
}
