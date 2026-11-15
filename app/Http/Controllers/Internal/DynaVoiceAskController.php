<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Atlas\DynaConversation;
use App\Services\Atlas\Dyna\DynaCapReachedException;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaVoiceTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** The realtime gateway asks Dyna a question on behalf of a signed-in person. Authenticated by signature, not session. */
class DynaVoiceAskController extends Controller
{
    public function __construct(
        private readonly DynaOrchestratorService $orchestrator,
        private readonly DynaVoiceTokens $tokens,
    ) {}

    public function ask(Request $request): JsonResponse
    {
        $resolved = $this->tokens->userForRequest($request);
        if (! $resolved) {
            // Signature problems are 401; a session that is unknown or revoked is 403. Both say nothing useful to an attacker.
            return response()->json(['message' => 'Not allowed.'], $this->signatureLooksBad($request) ? 401 : 403);
        }

        [$user, $sid] = $resolved;
        $data = $request->validate(['question' => ['required', 'string', 'max:4000']]);

        $conversation = ($id = $this->tokens->conversationId($sid))
            ? DynaConversation::where('user_id', $user->id)->find($id)
            : null;
        if (! $conversation) {
            $conversation = DynaConversation::create(['user_id' => $user->id, 'title' => 'Voice chat']);
            $this->tokens->rememberConversation($sid, $conversation->id);
        }

        $extra = [];
        $blocks = [];
        try {
            $message = $this->orchestrator->replyStreaming($user, $conversation, $data['question'], null, function (string $type, array $payload) use (&$extra, &$blocks) {
                if ($type === 'block') {
                    $blocks[] = $payload; // cards (tables, steps, reports) are drawn on the voice screen, not spoken
                } elseif ($type === 'action') {
                    $extra = array_merge($extra, $payload);
                } elseif ($type === 'navigate') {
                    $extra['navigate'] = $payload;
                }
            }, true);
        } catch (DynaCapReachedException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        } catch (\Throwable $e) {
            Log::error('Dyna voice ask failed', ['user_id' => $user->id, 'exception' => $e]);

            return response()->json(['message' => "I couldn't get that from Atlas right now."], 500);
        }

        return response()->json(['answer' => $message->content] + $extra + ($blocks ? ['blocks' => $blocks] : []));
    }

    private function signatureLooksBad(Request $request): bool
    {
        return ! $this->tokens->configured()
            || ! hash_equals(hash_hmac('sha256', $request->header('X-Dyna-Timestamp').'.'.$request->getContent(), (string) config('dyna.realtime.secret')), (string) $request->header('X-Dyna-Signature'))
            || abs(now()->timestamp - (int) $request->header('X-Dyna-Timestamp')) > 60;
    }
}
