<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class CalendarReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param  array<int, array{0:string,1:string}>  $details  [label, value] rows */
    public function __construct(
        public string $recipientName,
        public string $headerTitle,
        public string $lead,
        public array $details = [],
        public ?string $actionUrl = null,
    ) {}

    public function build()
    {
        return $this->subject('Reminder: '.$this->headerTitle)
            ->view('emails.calendar_reminder')
            ->with([
                'recipientName' => $this->recipientName,
                'headerTitle' => $this->headerTitle,
                'lead' => $this->lead,
                'details' => $this->details,
                'actionUrl' => $this->actionUrl,
            ]);
    }
}
