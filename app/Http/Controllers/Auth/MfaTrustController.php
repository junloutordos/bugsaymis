<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMfa;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "Trust this browser?" screen shown right after a correct code, recovery code or passkey.
 * It only works inside a session that has just passed the second factor.
 */
class MfaTrustController extends Controller
{
    /** Session flag set by the challenge when this screen should appear next. */
    public const SESSION_PROMPT = 'mfa_trust_prompt';

    public function __construct(private TrustedDeviceService $devices) {}

    public function show(Request $request): Response|RedirectResponse
    {
        if (! $this->canPrompt($request)) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('Auth/MfaTrust', [
            'email' => $request->user()->email,
            'trustDays' => (int) config('mfa.trust_days'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canPrompt($request)) {
            return response()->json(['message' => 'Please sign in again.'], 403);
        }

        Cookie::queue($this->devices->trust($request->user(), $request));

        return $this->finish($request);
    }

    public function skip(Request $request): JsonResponse
    {
        return $this->finish($request);
    }

    private function finish(Request $request): JsonResponse
    {
        $request->session()->forget(self::SESSION_PROMPT);

        return response()->json(['ok' => true, 'redirect' => $request->session()->pull('url.intended', route('dashboard'))]);
    }

    /** A pending prompt and a second factor passed within the last 10 minutes. */
    private function canPrompt(Request $request): bool
    {
        $fresh = $request->session()->get(EnsureMfa::SESSION_FRESH);

        return $request->session()->get(self::SESSION_PROMPT) === true
            && $request->session()->has(EnsureMfa::SESSION_VERIFIED)
            && $fresh && \Carbon\Carbon::parse($fresh)->gt(now()->subMinutes(10));
    }
}
