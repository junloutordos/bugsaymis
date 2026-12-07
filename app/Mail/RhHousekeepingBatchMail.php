<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Good Housekeeping Checklist notice (SWR-2026-0057): batch submitted, or no batch by 8:00 AM. Counts and a link only. */
class RhHousekeepingBatchMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<int, array{label:string, value:string}> $rows */
    public function __construct(
        public User $recipient,
        public string $title,
        public string $lead,
        public array $rows,
        public string $url,
        public string $button = 'Open the checklist',
    ) {}

    public function build()
    {
        return $this->subject($this->title)->view('emails.rh.housekeeping-batch');
    }
}
