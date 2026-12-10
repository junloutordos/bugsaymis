<?php

namespace App\Services\HR;

use App\Mail\CancellationRequestedMail;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Tells everyone who can act on a leave / gate pass cancellation request that one is waiting:
 * the requester's Division Chief, every HR user holding the module's force-cancel permission, and
 * — when no chief can decide (none assigned, or the requester is the chief) — every Administrator,
 * so a request can never sit where nobody is looking.
 */
class CancellationRequestNotifier
{
    /**
     * @param  array<string,string>  $details  label => value rows shown in the email
     * @param  callable|null  $chiefMail  fn (User $chief): Mailable — replaces the standard email for the
     *                                    chief (gate passes keep their signed approve/decline links)
     */
    public function notify(
        User $requester,
        string $label,
        string $controlNo,
        string $forcePermission,
        array $details,
        ?string $reason,
        ?callable $chiefMail = null,
        bool $notifyOcd = false,
    ): void {
        $recipients = $this->recipients($requester, $forcePermission, $notifyOcd);
        $inboxUrl = route('approvals.inbox');

        foreach ($recipients as $entry) {
            /** @var User $user */
            $user = $entry['user'];

            NotificationService::notifyUser($user, $label, $controlNo, 'Cancellation Requested', $inboxUrl);

            if (empty($user->email)) {
                continue;
            }

            try {
                $mail = ($entry['role'] === 'chief' && $chiefMail)
                    ? $chiefMail($user)
                    : new CancellationRequestedMail($label, $controlNo, $requester, $details, $reason, $entry['role'], $inboxUrl);

                Mail::to($user->email)->send($mail);
            } catch (\Throwable $e) {
                logger()->error('Failed to email a cancellation request', [
                    'label' => $label,
                    'control_no' => $controlNo,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return Collection<int,array{user:User,role:string}> role is chief | hr | ocd | admin
     */
    public function recipients(User $requester, string $forcePermission, bool $includeOcd = false): Collection
    {
        $entries = collect();

        $chief = $this->divisionChiefOf($requester);
        if ($chief) {
            $entries->put($chief->id, ['user' => $chief, 'role' => 'chief']);
        }

        $hr = User::query()
            ->where('status', '<>', 'inactive')
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', $forcePermission))
            ->get();

        foreach ($hr as $user) {
            if (! $entries->has($user->id)) {
                $entries->put($user->id, ['user' => $user, 'role' => 'hr']);
            }
        }

        // The Campus Director, when the document went through him (leave forwarded / approved, gate pass at his stage).
        if ($includeOcd) {
            $ocds = User::query()
                ->where('status', '<>', 'inactive')
                ->whereHas('roles', fn ($q) => $q->where('name', 'OCD'))
                ->get();

            foreach ($ocds as $user) {
                if (! $entries->has($user->id)) {
                    $entries->put($user->id, ['user' => $user, 'role' => 'ocd']);
                }
            }
        }

        // Nobody at the chief tier can decide — make sure an Administrator hears about it.
        if (! $chief) {
            $admins = User::query()
                ->where('status', '<>', 'inactive')
                ->whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))
                ->get();

            foreach ($admins as $user) {
                if (! $entries->has($user->id)) {
                    $entries->put($user->id, ['user' => $user, 'role' => 'admin']);
                }
            }
        }

        return $entries->reject(fn ($e) => $e['user']->id === $requester->id)->values();
    }

    private function divisionChiefOf(User $requester): ?User
    {
        if (! $requester->division_id) {
            return null;
        }

        $chiefId = \App\Models\Division::where('id', $requester->division_id)->value('division_chief_id');
        if (! $chiefId || (int) $chiefId === (int) $requester->id) {
            return null;
        }

        $chief = User::find($chiefId);

        return ($chief && $chief->status !== 'inactive') ? $chief : null;
    }
}
