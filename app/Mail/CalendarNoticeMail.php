<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** One generic notice for every Calendar of Activities event (date change asked / answered / escalated, entry cancelled / moved). */
class CalendarNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string,string> $rows */
    public function __construct(
        public string $recipientName,
        public string $headline,
        public string $intro,
        public array $rows,
        public string $url,
        public string $btnLabel = 'Open the calendar',
        public ?string $callout = null,
        public ?string $calloutTitle = null,
    ) {}

    public function build(): static
    {
        return $this->subject("[Calendar of Activities] {$this->headline}")->view('emails.calendar_notice');
    }
}
