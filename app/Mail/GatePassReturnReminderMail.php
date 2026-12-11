<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassReturnReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param list<array> $passes rows from GatePassReturnService::outstanding() */
    public function __construct(public User $employee, public array $passes) {}

    public function build()
    {
        $count = count($this->passes);

        return $this->subject('Please return your gate pass'.($count === 1 ? '' : 'es').' to HR ('.$count.')')
            ->view('emails.gatepass_return_reminder');
    }
}
