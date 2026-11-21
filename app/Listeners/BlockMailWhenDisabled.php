<?php

namespace App\Listeners;

use App\Services\SystemSettings;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * Global outbound-email kill switch (System Settings > Notifications). When switched off, every message is
 * cancelled at send time — queued mail included, because the event fires inside the worker when the job runs.
 * Blocked mail is dropped, never held. Fails open: any trouble reading the setting lets the mail go out.
 */
class BlockMailWhenDisabled
{
    public function handle(MessageSending $event): ?bool
    {
        try {
            if (app(SystemSettings::class)->get('notifications.email_enabled') !== false) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        try {
            Log::warning('Outgoing email blocked: email is switched off in System Settings.', [
                'recipient_count' => count($event->message->getTo()) + count($event->message->getCc()) + count($event->message->getBcc()),
                'notification' => is_string($event->data['__laravel_notification'] ?? null) ? $event->data['__laravel_notification'] : null,
            ]);
        } catch (\Throwable) {
            // Logging must never decide whether a message is blocked.
        }

        return false;
    }
}
