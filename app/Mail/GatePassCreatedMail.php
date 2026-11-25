<?php

namespace App\Mail;

use App\Services\HR\GatePassPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassCreatedMail extends Mailable
{
    use Queueable, SerializesModels;

    public $gatepass;
    public $approveUrl;
    public $declineUrl;
    public $recipientName;
    public $reviewFirst;
    public $stage;

    /** $reviewFirst: the approve link opens a details page with a Confirm button (OCD) instead of approving on click. */
    public function __construct($gatepass, $approveUrl, $declineUrl = null, $recipientName = null, $reviewFirst = false, $stage = null)
    {
        $this->stage = $stage;
        $this->reviewFirst = $reviewFirst;
        $this->gatepass = $gatepass;
        $this->approveUrl = $approveUrl;
        $this->declineUrl = $declineUrl;
        $this->recipientName = $recipientName;
    }

    public function build()
    {
        $details = GatePassPresenter::forMail($this->gatepass);

        return $this->subject('Gate Pass Approval: '.($details['requester_name'] ?? 'Employee').($details['date_label'] ? ' · '.$details['date_label'] : ''))
                    ->view('emails.gatepass_created')
                    ->with([
                        'g' => $details,
                        'recipientName' => $this->recipientName,
                        'reviewFirst' => $this->reviewFirst,
                        'stage' => $this->stage,
                        'gatepass' => $this->gatepass,
                        'approveUrl' => $this->approveUrl,
                        'declineUrl' => $this->declineUrl,
                    ]);
    }
}
