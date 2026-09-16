<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassCancellationRequestedMail extends Mailable
{
    use Queueable, SerializesModels;

    public $gatepass;
    public $requester;
    public $approveUrl;
    public $declineUrl;

    public function __construct($gatepass, $requester, $approveUrl, $declineUrl = null)
    {
        $this->gatepass = $gatepass;
        $this->requester = $requester;
        $this->approveUrl = $approveUrl;
        $this->declineUrl = $declineUrl;
    }

    public function build()
    {
        return $this->subject('Gate Pass Cancellation — Approval Needed')
                    ->view('emails.gatepass_cancellation_requested')
                    ->with([
                        'gatepass'   => $this->gatepass,
                        'requester'  => $this->requester,
                        'approveUrl' => $this->approveUrl,
                        'declineUrl' => $this->declineUrl,
                    ]);
    }
}
