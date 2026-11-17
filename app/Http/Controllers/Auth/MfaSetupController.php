<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMfa;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MfaSetupController extends Controller
{
    public function __construct(
        private MfaPolicy $policy,
        private MfaService $mfa,
        private TrustedDeviceService $devices,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            // Already has TOTP: the only reason to be here is a role that requires a passkey.
            if ($this->policy->mustRegisterPasskey($user)) {
                return Inertia::render('Auth/MfaSetup', [
                    'mode' => 'passkey',
                    'forced' => true,
                    'enforceAt' => null,
                    'passkeysEnabled' => true,
                ]);
            }

            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/MfaSetup', [
            'mode' => 'totp',
            'forced' => $this->policy->mustEnroll($user),
            'enforceAt' => $this->policy->enforceAt()?->toIso8601String(),
            'passkeysEnabled' => app(PasskeyService::class)->enabled(),
        ]);
    }

    public function begin(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is already set up. Ask an administrator to reset it if you need to change phones.'], 409);
        }

        return response()->json($this->mfa->beginEnrollment($user));
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is already set up.'], 409);
        }

        $codes = $this->mfa->confirmEnrollment($user, $data['code']);

        if ($codes === false) {
            return response()->json([
                'message' => empty($user->two_factor_secret)
                    ? 'Start the setup again to get a new QR code.'
                    : "That code didn't match. Check your authenticator app and try again.",
            ], 422);
        }

        $request->session()->put(EnsureMfa::SESSION_VERIFIED, now()->toIso8601String());
        $request->session()->put(EnsureMfa::SESSION_FRESH, now()->toIso8601String());

        return response()->json(['recovery_codes' => $codes]);
    }

    public function regenerate(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        $result = $this->mfa->verify($user, $data['code']);
        if (! $result->ok) {
            return response()->json(['message' => "That code didn't match.", 'reason' => $result->reason, 'retry_after' => $result->retryAfter], $result->reason === 'locked' ? 429 : 422);
        }

        $codes = $this->mfa->regenerateRecoveryCodes($user);
        // New codes mean something may be wrong: every browser that skipped the code has to prove it again.
        $this->devices->revokeAll($user);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function devices(Request $request): JsonResponse
    {
        return response()->json(['devices' => $this->devices->list($request->user(), $request)->values()]);
    }

    public function destroyDevice(Request $request, int $device): JsonResponse
    {
        $this->devices->revoke($request->user(), $device);

        return response()->json(['ok' => true]);
    }

    public function revokeAllDevices(Request $request): JsonResponse
    {
        $this->devices->revokeAll($request->user());

        return response()->json(['ok' => true]);
    }
}
