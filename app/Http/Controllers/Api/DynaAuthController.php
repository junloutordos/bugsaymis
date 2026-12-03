<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Atlas\Dyna\DynaGoogleClientFactory;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DynaAuthController extends Controller
{
    private const TICKET_PREFIX = 'dyna_mfa_ticket:';

    public function __construct(
        private readonly DynaGoogleClientFactory $googleClientFactory,
        private readonly MfaPolicy $mfaPolicy,
        private readonly MfaService $mfa,
    ) {}

    public function loginWithGoogle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        try {
            $payload = $this->googleClientFactory->make()->verifyIdToken($validated['id_token']);
        } catch (\Throwable) {
            $payload = false;
        }

        if (! $payload || empty($payload['email'])) {
            return response()->json(['message' => 'Google sign-in could not be verified.'], 401);
        }

        $user = User::where('email', $payload['email'])->first();

        if (! $user) {
            return response()->json(['message' => 'No Atlas Account found for this Google account.'], 404);
        }

        if ($user->isSuspended()) {
            return response()->json(['message' => $user->suspensionMessage()], 403);
        }

        $decision = app(DynaAccess::class)->decide($user);
        if (! $decision->allowed) {
            return response()->json(['message' => $decision->message()], 403);
        }

        if ($this->mfaPolicy->mustChallenge($user)) {
            // Google proved who they are; the second factor is still owed. Hand back a short-lived, single-use ticket.
            $ticket = Str::random(40);
            Cache::put(self::TICKET_PREFIX.$ticket, ['user_id' => $user->id, 'device_name' => $validated['device_name']], now()->addMinutes(5));

            return response()->json(['mfa_required' => true, 'mfa_ticket' => $ticket], 202);
        }

        if ($this->mfaPolicy->mustEnroll($user)) {
            return response()->json([
                'message' => 'Two-step sign-in is now required. Set it up on the Atlas website first, then sign in to Dyna again.',
                'setup_url' => route('mfa.setup'),
            ], 403);
        }

        return $this->issueToken($user, $validated['device_name']);
    }

    /** Second step of a Dyna sign-in: exchange the ticket plus a TOTP (or recovery) code for the token. */
    public function loginWithMfa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mfa_ticket' => ['required', 'string', 'max:100'],
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:20'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:30'],
        ]);

        $ticket = Cache::get(self::TICKET_PREFIX.$data['mfa_ticket']);
        $user = $ticket ? User::find($ticket['user_id']) : null;

        if (! $user) {
            return response()->json(['message' => 'This sign-in expired. Please start again.'], 401);
        }

        if ($user->isSuspended()) {
            Cache::forget(self::TICKET_PREFIX.$data['mfa_ticket']);

            return response()->json(['message' => $user->suspensionMessage()], 403);
        }

        if (($user->status ?? 'active') !== 'active' || ! app(DynaAccess::class)->decide($user)->allowed) {
            Cache::forget(self::TICKET_PREFIX.$data['mfa_ticket']);

            return response()->json(['message' => 'Dyna is not available for this account.'], 403);
        }

        $result = filled($data['code'] ?? null)
            ? $this->mfa->verify($user, $data['code'])
            : $this->mfa->verifyRecoveryCode($user, $data['recovery_code']);

        if (! $result->ok) {
            return response()->json([
                'message' => $result->reason === 'locked' ? 'Too many attempts. Try again later.' : "That code didn't match.",
                'reason' => $result->reason,
                'retry_after' => $result->retryAfter,
            ], $result->reason === 'locked' ? 429 : 422);
        }

        Cache::forget(self::TICKET_PREFIX.$data['mfa_ticket']);

        return $this->issueToken($user, $ticket['device_name']);
    }

    private function issueToken(User $user, string $deviceName): JsonResponse
    {
        $user->tokens()->where('name', $deviceName)->delete();
        $token = $user->createToken($deviceName, ['dyna'], now()->addDays(90))->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => ['name' => $user->name, 'email' => $user->email],
        ]);
    }
}
