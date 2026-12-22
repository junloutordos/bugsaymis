<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ProductionAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public array $errors, public array $jobs) {}

    public function build(): static
    {
        $total = count($this->errors) + count($this->jobs);

        return $this
            ->subject("[BugSayMis alert] {$total} ".($total === 1 ? 'problem' : 'problems').' in production')
            ->view('emails.production_alert');
    }
}
