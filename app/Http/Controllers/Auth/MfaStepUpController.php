<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMfa;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Mfa\MfaResult;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MfaStepUpController extends Controller
{
    public function __construct(private MfaService $mfa, private PasskeyService $passkeys) {}

    public function show(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->hasMfaEnabled()) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('Auth/MfaChallenge', [
            'email' => $request->user()->email,
            'trustDays' => (int) config('mfa.trust_days'),
            'stepUp' => true,
            'passkeys' => [
                'enabled' => $this->passkeys->enabled(),
                'has' => $this->passkeys->enabled() && $this->passkeys->has($request->user()),
            ],
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        return $this->respond($request, $this->mfa->verify($request->user(), $data['code']));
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

        return $this->respond($request, $this->passkeys->assert($request->user(), $data['credential']));
    }

    private function respond(Request $request, MfaResult $result): JsonResponse
    {
        $user = $request->user();

        if (! $result->ok) {
            return response()->json([
                'ok' => false,
                'reason' => $result->reason,
                'message' => match ($result->reason) {
                    'locked' => 'Too many attempts. Try again in '.max(1, (int) ceil(($result->retryAfter ?? 60) / 60)).' minute(s).',
                    'expired' => 'That passkey request expired. Please try again.',
                    'replayed' => 'That code was already used. Wait for the next one to appear and try again.',
                    default => "That didn't match. Check your authenticator app or passkey and try again.",
                },
                'retry_after' => $result->retryAfter,
            ], $result->reason === 'locked' ? 429 : 422);
        }

        $request->session()->put(EnsureMfa::SESSION_FRESH, now()->toIso8601String());

        try {
            AuditLogger::log(['action' => 'mfa.step_up_passed', 'auditable_type' => User::class, 'auditable_id' => $user->getKey()]);
        } catch (\Throwable $e) {
            \Log::warning('MFA audit failed: '.$e->getMessage());
        }

        return response()->json(['ok' => true, 'redirect' => $request->session()->pull('url.intended')]);
    }
}
