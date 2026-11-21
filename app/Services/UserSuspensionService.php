<?php

namespace App\Services;

use App\Mail\AccountSuspendedMail;
use App\Mail\AccountUnsuspendedMail;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaVoiceTokens;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class UserSuspensionService
{
    public function suspend(User $target, User $actor, string $reason, ?Carbon $until): void
    {
        if ($target->id === $actor->id) {
            throw ValidationException::withMessages(['user' => 'You cannot suspend your own account.']);
        }
        if ($this->isLastActiveAdmin($target)) {
            throw ValidationException::withMessages(['user' => 'You cannot suspend the last active Administrator.']);
        }

        DB::transaction(function () use ($target, $actor, $reason, $until) {
            $target->forceFill([
                'suspended_at' => now(),
                'suspended_until' => $until,
                'suspended_by' => $actor->id,
                'suspension_reason' => $reason,
            ])->save();

            DB::table('sessions')->where('user_id', $target->id)->delete();
            $target->tokens()->delete();
            // Deleting session rows never fires Logout, so open Dyna voice sessions must be ended here.
            app(DynaVoiceTokens::class)->endSessionsFor($target);

            AuditLogger::log([
                'action' => 'user.suspended',
                'auditable_type' => User::class,
                'auditable_id' => $target->id,
                'new_values' => [
                    'reason' => $reason,
                    'until' => $until?->toDateTimeString(),
                ],
            ]);
        });

        if ($target->email) {
            Mail::to($target->email)->queue(new AccountSuspendedMail($target, $reason, $until));
        }
    }

    public function unsuspend(User $target, User $actor): void
    {
        DB::transaction(function () use ($target) {
            $target->forceFill([
                'suspended_at' => null,
                'suspended_until' => null,
                'suspended_by' => null,
                'suspension_reason' => null,
            ])->save();

            AuditLogger::log([
                'action' => 'user.unsuspended',
                'auditable_type' => User::class,
                'auditable_id' => $target->id,
            ]);
        });

        if ($target->email) {
            Mail::to($target->email)->queue(new AccountUnsuspendedMail($target));
        }
    }

    /** True when the target is an active Administrator and no other active, unsuspended Administrator exists. */
    private function isLastActiveAdmin(User $target): bool
    {
        $isAdmin = $target->roles()->where('name', 'Administrator')->exists();
        if (! $isAdmin) {
            return false;
        }

        $others = User::whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))
            ->where('status', '<>', 'inactive')
            ->whereKeyNot($target->id)
            ->get()
            ->filter(fn (User $u) => ! $u->isSuspended());

        return $others->isEmpty();
    }
}
