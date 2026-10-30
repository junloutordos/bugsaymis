<?php

namespace App\Mail\Support;

use App\Models\EmailSuppression;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Drops recipients SES reported as hard-bounced or complained about, and
 * cancels the send when nobody is left. Returning false from a MessageSending
 * listener stops the message.
 */
class SkipSuppressedRecipients
{
    public function handle(MessageSending $event): ?bool
    {
        $email = $event->message;
        $all = array_merge($email->getTo(), $email->getCc(), $email->getBcc());
        if ($all === []) {
            return null;
        }

        $blocked = EmailSuppression::whereIn('email', array_map(fn (Address $a) => mb_strtolower($a->getAddress()), $all))
            ->pluck('email')->all();
        if ($blocked === []) {
            return null;
        }

        $keep = fn (array $addresses) => array_values(array_filter(
            $addresses,
            fn (Address $a) => ! in_array(mb_strtolower($a->getAddress()), $blocked, true),
        ));
        foreach (['To' => 'to', 'Cc' => 'cc', 'Bcc' => 'bcc'] as $header => $setter) {
            $remaining = $keep($email->{'get'.$header}());
            $remaining === []
                ? $email->getHeaders()->remove($header)
                : $email->{$setter}(...$remaining);
        }

        return $keep($all) === [] ? false : null;
    }
}
