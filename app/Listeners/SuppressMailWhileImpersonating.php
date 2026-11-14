<?php

namespace App\Listeners;

use App\Services\AuditLogger;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Mail\Events\MessageSending;

/**
 * While an Administrator is viewing as someone, no email leaves the system — a test session must never
 * email a real approver. Held-back mail is written to the audit trail instead.
 */
class SuppressMailWhileImpersonating
{
    public function handle(MessageSending $event): ?bool
    {
        $impersonation = app(ImpersonationService::class);
        if (! $impersonation->shouldSuppressMail()) {
            return null;
        }

        $sessionId = $impersonation->sessionIdForMail();
        $impersonation->bump('mail_held_count', $sessionId);

        try {
            AuditLogger::log([
                'action' => 'impersonation.mail_suppressed',
                'impersonation_session_id' => $sessionId,
                'new_values' => [
                    'subject' => $event->message->getSubject(),
                    'to' => array_map(fn ($a) => $a->getAddress(), $event->message->getTo()),
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Could not audit a held-back email: '.$e->getMessage());
        }

        return false;
    }
}
