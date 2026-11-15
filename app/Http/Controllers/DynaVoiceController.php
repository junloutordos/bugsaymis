<?php

namespace App\Http\Controllers;

use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Atlas\Dyna\DynaVoiceTokens;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Hands the browser a short-lived token for the realtime voice gateway. */
class DynaVoiceController extends Controller
{
    public function __construct(
        private readonly DynaAccess $access,
        private readonly DynaVoiceTokens $tokens,
    ) {}

    public function token(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->access->voiceEnabled($user)) {
            return response()->json(['message' => "Voice isn't turned on for your account."], 403);
        }

        if (! $this->tokens->configured()) {
            return response()->json(['message' => "Voice isn't available right now. Please use the text chat."], 503);
        }

        $issued = $this->tokens->issue($user);
        AuditLogger::log(['user_id' => $user->id, 'action' => 'dyna.voice.started', 'new_values' => ['session_id' => $issued['session_id']]]);

        return response()->json(['token' => $issued['token'], 'url' => $issued['url'], 'expires_in' => $issued['expires_in']]);
    }
}
