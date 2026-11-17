<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\MfaPasskey;
use App\Services\Mfa\PasskeyException;
use App\Services\Mfa\PasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Managing a person's own passkeys (add, rename, remove). Sign-in with one lives in the challenge/step-up controllers. */
class PasskeyController extends Controller
{
    public function __construct(private PasskeyService $passkeys) {}

    public function options(Request $request): JsonResponse
    {
        try {
            return response()->json($this->passkeys->registrationOptions($request->user()));
        } catch (PasskeyException $e) {
            return $this->failure($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'array'], 'name' => ['required', 'string', 'max:100']]);

        try {
            $passkey = $this->passkeys->register($request->user(), $data['credential'], $data['name']);
        } catch (PasskeyException $e) {
            return $this->failure($e);
        }

        return response()->json(['passkey' => $this->present($passkey)]);
    }

    public function update(Request $request, int $passkey): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        try {
            $this->passkeys->rename($request->user(), $passkey, $data['name']);
        } catch (PasskeyException $e) {
            return $this->failure($e);
        }

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, int $passkey): JsonResponse
    {
        try {
            $this->passkeys->remove($request->user(), $passkey);
        } catch (PasskeyException $e) {
            return $this->failure($e);
        }

        return response()->json(['ok' => true]);
    }

    /** What the browser may know about a passkey. Never the stored credential record or the credential id. */
    private function present(MfaPasskey $passkey): array
    {
        return [
            'id' => $passkey->id,
            'name' => $passkey->name,
            'device_type' => $this->passkeys->deviceType($passkey),
            'created_at' => $passkey->created_at?->toIso8601String(),
            'last_used_at' => $passkey->last_used_at?->toIso8601String(),
        ];
    }

    private function failure(PasskeyException $e): JsonResponse
    {
        $status = match ($e->reason) {
            'totp_required', 'duplicate', 'none_registered' => 409,
            'not_found' => 404,
            default => 422,
        };

        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $status);
    }
}
