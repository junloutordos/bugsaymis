<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMfa;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Mfa\MfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MfaStepUpController extends Controller
{
    public function __construct(private MfaService $mfa) {}

    public function show(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->hasMfaEnabled()) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('Auth/MfaChallenge', [
            'email' => $request->user()->email,
            'trustDays' => (int) config('mfa.trust_days'),
            'stepUp' => true,
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        $result = $this->mfa->verify($user, $data['code']);

        if (! $result->ok) {
            return response()->json([
                'ok' => false,
                'reason' => $result->reason,
                'message' => match ($result->reason) {
                    'locked' => 'Too many attempts. Try again in '.max(1, (int) ceil(($result->retryAfter ?? 60) / 60)).' minute(s).',
                    'replayed' => 'That code was already used. Wait for the next one to appear and try again.',
                    default => "That code didn't match. Check your authenticator app and try again.",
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
