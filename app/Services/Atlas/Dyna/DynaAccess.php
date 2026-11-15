<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Atlas\DynaAccessOverride;
use App\Models\Atlas\DynaSetting;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;

/**
 * The single place that decides whether an account may use Dyna, and with what limits.
 * Order: kill switch -> not an active employee -> Administrator -> deny override ->
 * allow override -> role grant (atlas.dyna.access) -> none. Default for anyone new is no access.
 */
class DynaAccess
{
    public function decide(User $user): DynaAccessDecision
    {
        return $this->evaluate(
            $user,
            (bool) DynaSetting::get('enabled', true),
            DynaAccessOverride::where('user_id', $user->id)->first(),
            fn () => $user->hasPermission('atlas.dyna.access'),
        );
    }

    /**
     * Decisions for many users with one override query and no per-user permission queries
     * (roles must be loaded with their permissions). Used by the admin page.
     *
     * @param  \Illuminate\Support\Collection<int, User>  $users  roles.permissions eager-loaded
     * @return array<int, DynaAccessDecision> keyed by user id
     */
    public function decideMany($users): array
    {
        $overrides = DynaAccessOverride::whereIn('user_id', $users->pluck('id'))->get()->keyBy('user_id');
        $enabled = (bool) DynaSetting::get('enabled', true); // once, not once per employee

        return $users->mapWithKeys(fn (User $u) => [
            $u->id => $this->evaluate(
                $u,
                $enabled,
                $overrides->get($u->id),
                fn () => $u->roles->contains(fn ($r) => $r->permissions->contains('name', 'atlas.dyna.access')),
            ),
        ])->all();
    }

    private function evaluate(User $user, bool $enabled, ?DynaAccessOverride $override, \Closure $hasRoleGrant): DynaAccessDecision
    {
        if (! $enabled) {
            return new DynaAccessDecision(false, 'disabled');
        }

        if (! $user->isSelfServiceEligible()) {
            return new DynaAccessDecision(false, 'not_employee');
        }

        // An Administrator can never be locked out by an override (protects the last admin).
        if ($user->isSuperAdmin()) {
            return new DynaAccessDecision(true, 'admin');
        }

        if ($override && $override->isActive()) {
            return $override->mode === 'deny'
                ? new DynaAccessDecision(false, 'denied')
                : new DynaAccessDecision(true, 'allowed');
        }

        if ($hasRoleGrant()) {
            return new DynaAccessDecision(true, 'role');
        }

        return new DynaAccessDecision(false, 'none');
    }

    public function allows(User $user): bool
    {
        return $this->decide($user)->allowed;
    }

    /** Questions per day. A per-user null falls back to the global default; 0 blocks asking. */
    public function dailyCap(User $user): int
    {
        $cap = $this->userSetting($user)?->daily_cap;

        return $cap ?? (int) DynaSetting::get('default_daily_cap', 30);
    }

    public function voiceEnabled(User $user): bool
    {
        $voice = $this->userSetting($user)?->voice_enabled;

        return $voice ?? (bool) DynaSetting::get('default_voice_enabled', false);
    }

    /** The voice Dyna speaks with: the person's own choice, else the master default, else the built-in calm female voice. */
    public function voiceId(User $user): string
    {
        $voices = array_keys((array) config('dyna.voices'));

        foreach ([$this->userSetting($user)?->voice_id, DynaSetting::get('default_voice_id'), config('dyna.default_voice')] as $candidate) {
            if (is_string($candidate) && in_array($candidate, $voices, true)) {
                return $candidate;
            }
        }

        return 'tiffany';
    }

    /** tap (default) | voice | auto. Per-action rules (always-tap for approvals) are enforced elsewhere. */
    public function confirmMode(User $user): string
    {
        return $this->userSetting($user)?->confirm_mode ?? 'tap';
    }

    private function userSetting(User $user): ?DynaUserSetting
    {
        return DynaUserSetting::where('user_id', $user->id)->first();
    }
}
