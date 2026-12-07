<?php

namespace App\Mail;

use App\Models\Digest\DigestEdition;
use Illuminate\Mail\Mailable;

/** Plain note to the owner when too many sends of an edition failed. */
class DigestFailureAlertMail extends Mailable
{
    public function __construct(public DigestEdition $edition) {}

    public function build(): static
    {
        $e = $this->edition;

        return $this->subject("Atlas digest: {$e->failed_count} of ".($e->sent_count + $e->failed_count)." sends failed ({$e->label})")
            ->text('emails.digest-failure-alert');
    }
}
