<?php

namespace App\Mail;

use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Row-rater notices: rows to rate, a not-applicable row to confirm, or an IPCR whose rows are all done. */
class IpcrV2RowsToRateMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public IpcrV2Record $ipcr,
        public User $recipient,
        public string $headline,
        public string $url,
    ) {}

    public function build()
    {
        return $this->subject("IPCR V2 — {$this->headline}")
            ->view('emails.ipcr-v2.rows_to_rate');
    }
}
