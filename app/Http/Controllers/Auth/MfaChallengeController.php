<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMfa;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaResult;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\PasskeyService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class MfaChallengeController extends Controller
{
    public function __construct(
        private MfaService $mfa,
        private MfaPolicy $policy,
        private TrustedDeviceService $devices,
        private PasskeyService $passkeys,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $this->policy->mustChallenge($user) || $request->session()->has(EnsureMfa::SESSION_VERIFIED)) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('Auth/MfaChallenge', [
            'email' => $user->email,
            'passkeys' => [
                'enabled' => $this->passkeys->enabled(),
                'has' => $this->passkeys->enabled() && $this->passkeys->has($user),
            ],
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        return $this->complete($request, fn ($user) => $this->mfa->verify($user, $data['code']));
    }

    public function recovery(Request $request): JsonResponse
    {
        $data = $request->validate(['recovery_code' => ['required', 'string', 'max:30']]);

        return $this->complete($request, fn ($user) => $this->mfa->verifyRecoveryCode($user, $data['recovery_code']));
    }

    public function passkeyOptions(Request $request): JsonResponse
    {
        try {
            return response()->json($this->passkeys->assertionOptions($request->user()));
        } catch (PasskeyException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }
    }

    public function passkeyVerify(Request $request): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'array']]);

        return $this->complete($request, fn ($user) => $this->passkeys->assert($user, $data['credential']));
    }

    private function complete(Request $request, callable $check): JsonResponse
    {
        $user = $request->user();

        if (($user->status ?? 'active') !== 'active') {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return response()->json(['message' => 'Unable to log in. Contact MIS administrator.'], 403);
        }

        // EnsureNotSuspended normally stops this first; kept so the second factor can never complete for one.
        if ($user->isSuspended()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return response()->json(['message' => $user->suspensionMessage()], 403);
        }

        /** @var MfaResult $result */
        $result = $check($user);

        if (! $result->ok) {
            return response()->json([
                'ok' => false,
                'reason' => $result->reason,
                'message' => $this->message($result),
                'retry_after' => $result->retryAfter,
            ], $result->reason === 'locked' ? 429 : 422);
        }

        $request->session()->regenerate();
        $request->session()->put(EnsureMfa::SESSION_VERIFIED, now()->toIso8601String());
        $request->session()->put(EnsureMfa::SESSION_FRESH, now()->toIso8601String());

        // Offer "Trust this browser?" on its own screen, unless this browser is already trusted.
        if (! $this->devices->isTrusted($user, $request)) {
            $request->session()->put(MfaTrustController::SESSION_PROMPT, true);

            return response()->json(['ok' => true, 'redirect' => route('mfa.trust')]);
        }

        return response()->json(['ok' => true, 'redirect' => $request->session()->pull('url.intended', route('dashboard'))]);
    }

    private function message(MfaResult $result): string
    {
        return match ($result->reason) {
            'locked' => 'Too many attempts. Try again in '.max(1, (int) ceil(($result->retryAfter ?? 60) / 60)).' minute(s).',
            'expired' => 'That passkey request expired. Please try again.',
            'replayed' => 'That code was already used. Wait for the next one to appear and try again.',
            default => "That code didn't match. Check your authenticator app and try again. If it keeps failing, make sure your phone's date and time are set automatically.",
        };
    }
}
