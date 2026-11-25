<?php

namespace App\Mail;

use App\Services\HR\GatePassPresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class GatePassStatusMail extends Mailable
{
    use Queueable, SerializesModels;

    public $gatepass;
    public $status;
    public $reason;
    public $actor;
    public $approveUrl;
    public $declineUrl;
    public $recipientName;

    /**
     * When $approveUrl / $declineUrl are given this is the "waiting for your approval" notice to the
     * Campus Director, addressed to $recipientName. Otherwise it is the status update to the requester.
     */
    public function __construct($gatepass, $status, $reason = null, $actor = null, $approveUrl = null, $declineUrl = null, $recipientName = null)
    {
        $this->recipientName = $recipientName;
        $this->gatepass = $gatepass;
        $this->status = $status;
        $this->reason = $reason;
        $this->actor = $actor;
        $this->approveUrl = $approveUrl;
        $this->declineUrl = $declineUrl;
    }

    public function build()
    {
        $isApproved = str_contains(strtolower($this->status), 'approved');
        $details = GatePassPresenter::forMail($this->gatepass);
        $forApprover = ! empty($this->approveUrl) || ! empty($this->declineUrl);

        if ($forApprover) {
            $subject = 'Gate Pass for Campus Director Approval: '.($details['requester_name'] ?? 'Employee').($details['date_label'] ? ' · '.$details['date_label'] : '');
        } elseif ($this->actor === 'Division Chief') {
            $subject = $isApproved ? 'Gate Pass Approved by your Division Chief' : 'Gate Pass Declined by your Division Chief';
        } else {
            $subject = $isApproved ? 'Your Gate Pass is Approved' : 'Your Gate Pass is Declined';
        }

        return $this->subject($subject)
                    ->view('emails.gatepass_status')
                    ->with([
                        'g' => $details,
                        'forApprover' => $forApprover,
                        'recipientName' => $this->recipientName,
                        'gatepass' => $this->gatepass,
                        'status' => $this->status,
                        'reason' => $this->reason,
                        'approveUrl' => $this->approveUrl,
                        'declineUrl' => $this->declineUrl,
                    ]);
    }
}
