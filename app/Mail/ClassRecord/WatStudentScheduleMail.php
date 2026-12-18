<?php

namespace App\Mail\ClassRecord;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Your assessments this week" — sent to each student of a section once the CID Chief approves that
 * section's Weekly Assessment Tracker. Carries the student's own schedule only; no scores.
 *
 * Sent from NotifyWatApprovedStudentsJob (already on the bulk queue), so this is a plain Mailable.
 * Every string here may contain teacher-entered text; the view escapes all of it.
 */
class WatStudentScheduleMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<int, array{date: string, label: string, items: array<int, array>}>  $days
     * @param  array{total: int, graded: int, major: int}  $counts
     */
    public function __construct(
        public readonly string $firstName,
        public readonly string $sectionLabel,
        public readonly string $weekRange,
        public readonly string $schoolYear,
        public readonly array $days,
        public readonly array $counts,
        public readonly ?string $coordinatorName = null,
        public readonly ?string $portalUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your assessments for {$this->weekRange} — {$this->sectionLabel}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.wat-student-schedule');
    }
}
