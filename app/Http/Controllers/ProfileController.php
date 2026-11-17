<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Division;
use App\Models\Office;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        $user = $request->user()->load(['roles']);

        // Resolve by FK to avoid naming conflict — users table has both
        // an 'office' string column and an office() relationship.
        $division = $user->division_id ? Division::select('id', 'division_name as name')->find($user->division_id) : null;
        $office   = $user->office_id   ? Office::select('id', 'name')->find($user->office_id)     : null;

        $policy = app(MfaPolicy::class);
        $passkeyService = app(PasskeyService::class);

        return Inertia::render('Profile/Index', [
            'mfa' => [
                'enabled'           => $user->hasMfaEnabled(),
                'confirmedAt'       => $user->two_factor_confirmed_at?->toIso8601String(),
                'recoveryRemaining' => app(MfaService::class)->recoveryCodesRemaining($user),
                'state'             => $policy->state(),
                'enforceAt'         => $policy->enforceAt()?->toIso8601String(),
                'exemptUntil'       => $policy->isExempt($user) ? $user->mfa_exempt_until->toDateString() : null,
                'trustDays'         => (int) config('mfa.trust_days'),
                'devices'           => $user->hasMfaEnabled() ? app(TrustedDeviceService::class)->list($user, $request)->values() : [],
            ] + ($passkeyService->enabled() && $user->hasMfaEnabled() ? [
                // Only what a person may see: never the credential id or the stored credential record.
                'passkeys' => ['items' => $user->passkeys()->orderBy('created_at')->get()->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'device_type' => $passkeyService->deviceType($p),
                    'created_at' => $p->created_at?->toIso8601String(),
                    'last_used_at' => $p->last_used_at?->toIso8601String(),
                ])->values()],
            ] : []),
            'profile' => [
                'id'              => $user->id,
                'name'            => $user->name,
                'nickname'        => $user->nickname,
                'prenominal_title'  => $user->prenominal_title,
                'postnominal_title' => $user->postnominal_title,
                'email'           => $user->email,
                'position'        => $user->position,
                'specialization'  => $user->specialization,
                'sex'             => $user->sex,
                'emp_category'    => $user->emp_category,
                'employee_no'     => $user->employee_no,
                'salary_grade'    => $user->salary_grade,
                'salary_step'     => $user->salary_step,
                'status'          => $user->status,
                'division'        => $division ? $division->only('id', 'name') : null,
                'office'          => $office   ? $office->only('id', 'name')   : null,
                'roles'           => $user->roles->pluck('name'),
                'profile_picture' => $user->profile_picture,
                'has_signature'   => (bool) $user->electronic_signature,
            ],
        ]);
    }

    public function update(ProfileUpdateRequest $request)
    {
        $validated = $request->validated();

        $user = $request->user();
        $user->name            = $validated['name'];
        $user->specialization  = $validated['specialization'] ?? $user->specialization;

        if (array_key_exists('nickname', $validated)) {
            $nickname = trim((string) $validated['nickname']);
            $user->nickname = $nickname !== '' ? $nickname : null;
        }

        if (array_key_exists('prenominal_title', $validated)) {
            $prenominal = trim((string) $validated['prenominal_title']);
            $user->prenominal_title = $prenominal !== '' ? $prenominal : null;
        }

        if (array_key_exists('postnominal_title', $validated)) {
            $postnominal = trim((string) $validated['postnominal_title']);
            $user->postnominal_title = $postnominal !== '' ? $postnominal : null;
        }

        if (! empty($validated['profile_photo_base64'])) {
            $raw  = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $validated['profile_photo_base64']));
            $ext  = str_contains($validated['profile_photo_mime'] ?? '', 'png') ? 'png' : 'jpg';
            $path = 'profile_pictures/' . $user->id . '_' . time() . '.' . $ext;

            Storage::disk('s3')->put($path, $raw);

            // Delete old photo from S3
            if ($user->profile_picture && $user->profile_picture !== $path) {
                Storage::disk('s3')->delete($user->profile_picture);
            }

            $user->profile_picture = $path;
        }

        $user->save();

        return back()->with('success', 'Profile updated successfully.');
    }
}
