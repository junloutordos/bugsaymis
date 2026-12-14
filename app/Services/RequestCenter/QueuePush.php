<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\Ticket;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** Web Push to a signed-out client's phone, for when the screen is off. */
class QueuePush
{
    /** The browser vendors' push services. The endpoint comes from an anonymous client, so nothing else is contacted. */
    private const HOSTS = ['fcm.googleapis.com', '.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'];

    public static function allowed(string $endpoint): bool
    {
        $url = parse_url($endpoint);
        if (($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['port'])) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');

        return collect(self::HOSTS)->contains(fn ($h) => str_starts_with($h, '.') ? str_ends_with($host, $h) : $host === $h);
    }

    public function send(Ticket $ticket, string $title, string $body): void
    {
        $sub = $ticket->push_subscription;
        $public = env('VAPID_PUBLIC_KEY');
        $private = env('VAPID_PRIVATE_KEY');
        if (! $sub || ! $public || ! $private || ! self::allowed($sub['endpoint'])) {
            return;
        }
        try {
            $push = new WebPush(['VAPID' => ['subject' => env('VAPID_SUBJECT', 'mailto:portal@crc.pshs.edu.ph'), 'publicKey' => $public, 'privateKey' => $private]], ['TTL' => 600], 5);
            $push->sendOneNotification(
                Subscription::create(['endpoint' => $sub['endpoint'], 'publicKey' => $sub['p256dh'], 'authToken' => $sub['auth'], 'contentEncoding' => 'aes128gcm']),
                json_encode(['title' => $title, 'body' => $body, 'tag' => "rc-{$ticket->id}", 'data' => ['url' => route('request-center.line.ticket', $ticket->token)]]),
            );
        } catch (\Throwable $e) {
            Log::warning('Queue push failed: '.$e->getMessage());
        }
    }
}
