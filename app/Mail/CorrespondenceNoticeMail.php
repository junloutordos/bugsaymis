<?php

namespace App\Mail;

use App\Models\Correspondence\Correspondence;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * General notice only. Deliberately carries NO scholar name, subject or letter content:
 * if the address is wrong, the stranger learns only that a letter exists.
 */
class CorrespondenceNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Correspondence $correspondence,
        public string $viewUrl,
        public Carbon $expiresAt,
    ) {}

    public function build(): static
    {
        return $this->subject('A letter from the PSHS-CRC Records Office')
            ->view('emails.correspondence-notice')
            ->with([
                'reference' => $this->correspondence->reference_no,
                'viewUrl'   => $this->viewUrl,
                'expiresAt' => $this->expiresAt->timezone('Asia/Manila'),
            ]);
    }
}
