<?php

namespace App\Mail;

use App\Models\Correspondence\Correspondence;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Release confirmation to the requesting personnel (internal, so the subject may name the request). */
class CorrespondenceReleasedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Correspondence $correspondence, public int $recipientCount) {}

    public function build(): static
    {
        return $this->subject("Your letter {$this->correspondence->reference_no} has been released")
            ->view('emails.correspondence-released')
            ->with([
                'correspondence' => $this->correspondence,
                'recipientCount' => $this->recipientCount,
                'url'            => route('correspondences.show', $this->correspondence->id),
            ]);
    }
}
