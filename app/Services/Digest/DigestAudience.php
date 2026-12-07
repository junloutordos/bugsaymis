<?php

namespace App\Services\Digest;

use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Support\Collection;

/** Who may receive a digest type, and — when someone is held back — why. Staff accounts only. */
class DigestAudience
{
    /** Every active employee account: the people a delivery row (sent or skipped) is recorded for. */
    public function candidates(DigestType $type): Collection
    {
        return User::employees()->where('status', '<>', 'inactive')->with('roles')->orderBy('id')->get();
    }

    /** Candidates who will actually be emailed. */
    public function recipients(DigestType $type): Collection
    {
        return $this->candidates($type)->filter(fn (User $u) => $this->classify($type, $u) === null)->values();
    }

    /** null = eligible, otherwise the skip reason recorded on the delivery. */
    public function classify(DigestType $type, User $user): ?string
    {
        if (trim((string) $user->email) === '') {
            return 'no_email';
        }
        if ($user->isSuspended()) {
            return 'suspended';
        }
        if ($type->audience_roles && ! $user->hasAnyRole($type->audience_roles)) {
            return 'not_in_audience';
        }
        if ($type->rollout_mode === 'owner_only' && ! $this->isOwner($user)) {
            return 'owner_only';
        }
        if (! $type->isSubscribed($user) || ! NotificationPreferenceService::shouldDeliver($user, 'digest', 'email')) {
            return 'unsubscribed';
        }

        return null;
    }

    private function isOwner(User $user): bool
    {
        $owner = (string) config('digests.owner_email');

        return $owner !== '' && strcasecmp($owner, (string) $user->email) === 0;
    }
}
