<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassReturnSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $recipient, public string $month, public array $stats, public string $url) {}

    public function build()
    {
        return $this->subject("Unreturned gate passes for {$this->month}: {$this->stats['passes']}")
            ->view('emails.gatepass_return_summary');
    }
}
