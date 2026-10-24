<?php

namespace App\Mail\Support;

use Illuminate\Mail\Events\MessageSending;

/**
 * Replaces any remote reference to the Atlas logo with an inline (cid:)
 * attachment. Mailables already embed it via $message->embed(), but mail
 * built outside a Mailable (payslips via Mail::send([], [], ...)->html(),
 * Laravel's built-in notifications) can only point at a URL — which mail
 * clients block by default and which is unreachable from dev.
 */
class EmbedAtlasLogo
{
    private const CID_NAME = 'atlas-logo-compact.png';

    public function handle(MessageSending $event): void
    {
        $email = $event->message;
        $html = $email->getHtmlBody();

        if (! is_string($html)) {
            return;
        }

        $pattern = '#src=(["\'])(?:https?:)?//[^"\']*/images/atlas-logo-compact\.png\1#i';
        if (! preg_match($pattern, $html)) {
            return;
        }

        $path = public_path('images/atlas-logo-compact.png');
        if (! is_file($path)) {
            return;
        }

        // Symfony resolves "cid:<name>" to the embedded part's Content-ID when the message is prepared.
        $email->html(preg_replace($pattern, 'src="cid:'.self::CID_NAME.'"', $html));
        $email->embedFromPath($path, self::CID_NAME, 'image/png');
    }
}
