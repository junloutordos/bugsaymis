<?php

namespace App\Support;

use App\Models\User;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Support\Facades\Mail;

/**
 * Preference-aware replacement for Mail::to(): honours the recipient's email
 * toggle for $category. Do Not Disturb never affects email.
 *
 *   NotifyMail::to($user, 'reminders')->queue(new SomeMail(...));
 */
class NotifyMail
{
    public static function to(User|string $recipient, string $category)
    {
        if ($recipient instanceof User
            && ! NotificationPreferenceService::shouldDeliver($recipient, $category, 'email')) {
            return new class {
                public function __call($name, $args) { return null; }
            };
        }

        return Mail::to($recipient);
    }
}
