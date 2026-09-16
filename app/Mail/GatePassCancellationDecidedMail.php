<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassCancellationDecidedMail extends Mailable
{
    use Queueable, SerializesModels;

    public $gatepass;
    public $outcome; // 'approved' | 'rejected'

    public function __construct($gatepass, $outcome)
    {
        $this->gatepass = $gatepass;
        $this->outcome = $outcome;
    }

    public function build()
    {
        $subject = $this->outcome === 'approved'
            ? 'Your Gate Pass has been Cancelled'
            : 'Your Gate Pass Cancellation Request was Declined';

        return $this->subject($subject)
                    ->view('emails.gatepass_cancellation_decided')
                    ->with([
                        'gatepass' => $this->gatepass,
                        'outcome'  => $this->outcome,
                    ]);
    }
}
