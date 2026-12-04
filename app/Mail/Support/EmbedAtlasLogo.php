<?php

namespace App\Mail\Support;

use Illuminate\Mail\Events\MessageSending;

/**
 * Replaces any remote reference to the Atlas logo or email artwork with an inline (cid:)
 * attachment. Mailables already embed it via $message->embed(), but mail
 * built outside a Mailable (payslips via Mail::send([], [], ...)->html(),
 * Laravel's built-in notifications) can only point at a URL — which mail
 * clients block by default and which is unreachable from dev.
 */
class EmbedAtlasLogo
{
    public function handle(MessageSending $event): void
    {
        $email = $event->message;
        $html = $email->getHtmlBody();

        if (! is_string($html)) {
            return;
        }

        $pattern = '#src=(["\'])(?:https?:)?//[^"\']*/images/(atlas-logo-compact\.png|email/[a-z0-9-]+\.png)\1#i';
        if (! preg_match_all($pattern, $html, $matches)) {
            return;
        }

        foreach (array_unique($matches[2]) as $file) {
            $path = public_path('images/'.$file);
            if (! is_file($path)) {
                continue;
            }

            $cid = str_replace('/', '-', $file);
            $quoted = preg_quote($file, '#');

            // Symfony resolves "cid:<name>" to the embedded part's Content-ID when the message is prepared.
            $html = preg_replace('#src=(["\'])(?:https?:)?//[^"\']*/images/'.$quoted.'\1#i', 'src="cid:'.$cid.'"', $html);
            $email->embedFromPath($path, $cid, 'image/png');
        }

        $email->html($html);
    }
}
