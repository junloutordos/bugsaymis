<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\MfaResult;
use App\Services\Mfa\PasskeyService;
use App\Services\SignatureCredentialService;
use App\Services\SigningPasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class UserSignatureController extends Controller
{
    private const MAX_IMAGE_BYTES = 512000;

    public function __construct(
        private DigitalSignatureService $svc,
        private SignatureCredentialService $creds,
        private SigningPasskeyService $signingPasskeys,
        private PasskeyService $passkeys,
    ) {}

    public function show(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Profile/Signature', [
            'hasSignature' => ! empty($user->electronic_signature),
            'hasPin' => ! empty($user->signature_pin),
            'signatureUri' => $this->svc->getSignatureDataUri($user),
            'proofKind' => $this->creds->proofKind($user),
            'locked' => $this->creds->isLocked($user),
            'lockedAt' => $user->signature_locked_at?->toIso8601String(),
            'changedAt' => $user->signature_credentials_changed_at?->toIso8601String(),
            'activity' => $this->creds->activityFor($user),
            'passkey' => [
                'available' => $this->passkeys->enabled() && $user->hasMfaEnabled(),
                'enabled' => $user->usesSigningPasskey(),
                'hasPasskey' => $this->passkeys->enabled() && $this->passkeys->has($user),
            ],
        ]);
    }

    /** Set or change the PIN. Needs fresh proof; a PIN that already exists also needs the current PIN (unless "forgot"). */
    public function setPin(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $data = $request->validate([
            'pin' => ['required', 'digits:6', 'confirmed'],
            'pin_confirmation' => ['required'],
            'current_pin' => ['nullable', 'string'],
            'forgot' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();
        $had = ! empty($user->signature_pin);
        if ($had && ! $request->boolean('forgot')) {
            $this->creds->assertCurrentPin($user, $data['current_pin'] ?? null);
        }

        $this->svc->setPin($user, $data['pin']);
        $this->creds->recordChange($user, $had ? 'signature.pin_changed' : 'signature.pin_set', $request->boolean('forgot') ? ['forgot' => true] : []);

        return response()->json(['ok' => true]);
    }

    /** Replace the signature image. Needs fresh proof and the current PIN; the old image file is kept. */
    public function saveSignature(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $data = $request->validate([
            'signature_base64' => ['required', 'string', 'starts_with:data:image/png;base64,'],
            'current_pin' => ['nullable', 'string'],
        ]);
        $this->assertPng($data['signature_base64']);
        $user = $request->user();
        $had = ! empty($user->electronic_signature);
        $this->creds->assertCurrentPin($user, $data['current_pin'] ?? null);

        $this->svc->saveSignatureImage($user, $data['signature_base64']);
        $this->creds->recordChange($user, 'signature.image_replaced', ['first' => ! $had]);

        return response()->json(['ok' => true, 'signatureUri' => $this->svc->getSignatureDataUri($user->fresh())]);
    }

    public function removeSignature(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $data = $request->validate(['current_pin' => ['nullable', 'string']]);
        $user = $request->user();
        $this->creds->assertCurrentPin($user, $data['current_pin'] ?? null);

        $user->forceFill(['electronic_signature' => null])->save(); // the file stays: older documents may reference it
        $this->creds->recordChange($user, 'signature.image_removed');

        return response()->json(['ok' => true]);
    }

    /** Email a one-time code to people without two-step sign-in. Allowed while locked. */
    public function sendCode(Request $request): JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        $user = $request->user();
        if ($this->creds->proofKind($user) !== 'email') {
            return response()->json(['message' => 'Use your authenticator app to verify.'], 422);
        }
        $this->creds->sendEmailCode($user);

        return response()->json(['ok' => true]);
    }

    public function verifyCode(Request $request): JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        if (! $this->creds->verifyEmailCode($request->user(), $data['code'], $request)) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Ask for a new one.']);
        }

        return response()->json(['ok' => true]);
    }

    public function unlock(Request $request): JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        if ($proof = $this->proofRequired($request)) {
            return $proof;
        }
        $this->creds->unlock($request->user());

        return response()->json(['ok' => true]);
    }

    /** The "This wasn't me" link from the alert email: signed, works signed out, idempotent. */
    public function lockViaLink(Request $request, User $user)
    {
        abort_unless($request->hasValidSignature(), 403);
        $this->creds->lock($user);

        return redirect()->route('login')->with('status', 'Your digital signing is locked. Sign in and unlock it from Profile → Digital Signature after verifying it is you.');
    }

    /** Administrator only (and fresh two-step sign-in via middleware). Nobody can set another person's PIN. */
    public function adminReset(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $this->creds->adminReset($user, $request->user());

        return response()->json(['ok' => true]);
    }

    public function verifyPin(Request $request)
    {
        $request->validate(['pin' => ['required', 'digits:6']]);

        return response()->json(['valid' => $this->svc->verifyPin($request->user(), $request->pin)]);
    }

    public function passkeyOptions(Request $request): JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        try {
            return response()->json($this->signingPasskeys->options($request->user()));
        } catch (PasskeyException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 409);
        }
    }

    /** A tap that approves signing: issues the one-time grant the signing modal then spends (`uses` > 1 only for bulk flows). */
    public function passkeyVerify(Request $request): JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        $data = $request->validate(['credential' => ['required', 'array'], 'uses' => ['nullable', 'integer', 'min:1', 'max:'.SigningPasskeyService::MAX_USES]]);

        return $this->passkeyResult($this->signingPasskeys->verify($request->user(), $data['credential'], (int) ($data['uses'] ?? 1)));
    }

    /** Turn passkey signing on. Needs fresh proof, a PIN (the fallback), a passkey, and one working test tap. */
    public function passkeyEnable(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $user = $request->user();
        if (empty($user->signature_pin)) {
            return response()->json(['message' => 'Set your signature PIN first. It stays as your fallback.'], 422);
        }
        if (! $this->passkeys->has($user)) {
            return response()->json(['message' => 'Add a passkey first.', 'reason' => 'none_registered'], 409);
        }
        // Proof and prerequisites are known: a preflight lets the page ask for the proof BEFORE the test tap, so a
        // step-up done with a passkey cannot overwrite the pending challenge (they share one session slot).
        if ($request->boolean('preflight')) {
            return response()->json(['ok' => true, 'preflight' => true]);
        }
        $data = $request->validate(['credential' => ['required', 'array'], 'current_pin' => ['nullable', 'string']]);
        // The PIN stays the root secret: a hijacked session with a freshly added passkey cannot switch to passkey signing.
        $this->creds->assertCurrentPin($user, $data['current_pin'] ?? null);

        $result = $this->passkeys->assert($user, $data['credential']);
        if (! $result->ok) {
            return $this->passkeyResult($result);
        }

        $user->forceFill(['signature_passkey_enabled' => true])->save();
        $this->creds->recordChange($user, 'signature.passkey_enabled');

        return response()->json(['ok' => true]);
    }

    public function passkeyDisable(Request $request): JsonResponse
    {
        if ($blocked = $this->guard($request)) {
            return $blocked;
        }
        $user = $request->user();
        $user->forceFill(['signature_passkey_enabled' => false])->save();
        $this->creds->recordChange($user, 'signature.passkey_disabled');

        return response()->json(['ok' => true]);
    }

    private function passkeyResult(MfaResult $result): JsonResponse
    {
        if ($result->ok) {
            return response()->json(['ok' => true]);
        }

        return response()->json([
            'ok' => false,
            'reason' => $result->reason,
            'message' => match ($result->reason) {
                'locked' => 'Too many attempts. Try again in '.max(1, (int) ceil(($result->retryAfter ?? 60) / 60)).' minute(s).',
                'expired' => 'That passkey request expired. Please try again.',
                default => "That passkey didn't match. Try again or use your PIN.",
            },
            'retry_after' => $result->retryAfter,
        ], $result->reason === 'locked' ? 429 : 422);
    }

    /** Rehearsal -> 403, locked -> 423, missing proof -> 428 (authenticator) or 409 (emailed code). */
    private function guard(Request $request): ?JsonResponse
    {
        abort_if(app(ImpersonationService::class)->rehearsalApplies(), 403);
        if ($this->creds->isLocked($request->user())) {
            return response()->json(['locked' => true, 'message' => 'Your signing is locked. Unlock it first.'], 423);
        }

        return $this->proofRequired($request);
    }

    private function proofRequired(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($this->creds->hasFreshProof($user, $request)) {
            return null;
        }

        return $this->creds->proofKind($user) === 'mfa'
            ? response()->json(['mfa_step_up' => true, 'message' => 'Enter a code from your authenticator app to continue.'], 428)
            : response()->json(['proof_required' => 'email', 'message' => 'Enter the code we email you to continue.'], 409);
    }

    private function assertPng(string $dataUri): void
    {
        $bytes = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if ($bytes === false || strlen($bytes) > self::MAX_IMAGE_BYTES || ! $info || $info['mime'] !== 'image/png') {
            throw ValidationException::withMessages(['signature_base64' => 'Use a PNG image under 500 KB.']);
        }
    }
}
