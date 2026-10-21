<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "Your grades are available" notice — deliberately carries no grades, only a pointer to AtlasGo. */
class ScmGradesReleasedMail extends Mailable
{
    use Queueable;

    /** @param list<string> $studentNames the learner(s) this notice is about */
    public function __construct(
        public readonly string $greetingName,
        public readonly bool $forParent,
        public readonly array $studentNames,
        public readonly string $quarterLabel,
        public readonly string $schoolYear,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->quarterLabel} grades are now available — S.Y. {$this->schoolYear}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.scm_grades_released');
    }
}
