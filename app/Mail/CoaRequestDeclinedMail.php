<?php

namespace App\Mail;

use App\Models\Administration\CoaVisit;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class CoaRequestDeclinedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public CoaVisit $visit) {}

    public function build(): static
    {
        return $this
            ->subject('Certificate of Appearance request declined — PSHS-CRC')
            ->view('emails.coa_request_declined')
            ->with(['visit' => $this->visit->loadMissing(['certificates', 'requester'])]);
    }
}
