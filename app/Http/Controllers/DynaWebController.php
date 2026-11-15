<?php

namespace App\Http\Controllers;

use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaMessage;
use App\Models\User;
use App\Models\Atlas\DynaUserSetting;
use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Atlas\Dyna\DynaBriefing;
use App\Services\Atlas\Dyna\DynaCapReachedException;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use App\Services\Atlas\Dyna\DynaUsageMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The in-app Dyna panel and page. Session-authenticated; access is enforced by the dyna.access middleware. */
class DynaWebController extends Controller
{
    public function __construct(
        private readonly DynaOrchestratorService $orchestrator,
        private readonly DynaAccess $access,
        private readonly DynaUsageMeter $meter,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Atlas/Dyna', [
            'conversations' => $this->conversationList($user),
            'suggested' => app(\App\Services\Atlas\Dyna\DynaSuggestions::class)->for($user),
            'settings' => [
                'voice_enabled' => $this->access->voiceEnabled($user),
                'confirm_mode' => $this->access->confirmMode($user),
                'streaming' => (bool) config('dyna.streaming'),
            ],
        ]);
    }

    public function chat(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $user = $request->user();

        try {
            // Check the limit first, so a refused question never leaves an empty chat in the history.
            $this->meter->assertCanAsk($user);
            $conversation = $this->conversationFor($user, $data);
            $answer = $this->orchestrator->reply($user, $conversation, $data['message'], $data['page_context'] ?? null);
        } catch (DynaCapReachedException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return response()->json(['conversation_id' => $conversation->id, 'answer' => $answer]);
    }

    public function stream(Request $request): StreamedResponse
    {
        $data = $this->validated($request);
        $user = $request->user();

        // Release the session lock so a long answer never blocks the user's other tabs, and keep going if the browser
        // disconnects (Stop, a closed tab) so the answer is still saved instead of leaving a question with no reply.
        $request->session()->save();
        ignore_user_abort(true);

        return response()->stream(function () use ($user, $data) {
            $send = function (string $event, array $payload) {
                echo "event: {$event}\ndata: ".json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            $conversation = null;

            try {
                $this->meter->assertCanAsk($user);
                $conversation = $this->conversationFor($user, $data);
                $send('conversation', ['id' => $conversation->id]);
                $message = $this->orchestrator->replyStreaming($user, $conversation, $data['message'], $data['page_context'] ?? null, $send);
                $send('done', ['message_id' => $message->id]);
            } catch (DynaCapReachedException $e) {
                $send('error', ['message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                Log::error('Dyna stream failed', ['user_id' => $user->id, 'conversation_id' => $conversation?->id, 'exception' => $e]);
                $send('error', ['message' => "Dyna couldn't answer right now. Please try again in a moment."]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            // Tells nginx not to buffer this response, so tokens reach the browser as they are written.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function briefing(Request $request, DynaBriefing $briefing): JsonResponse
    {
        $user = $request->user();
        $enabled = $briefing->enabled($user);
        $data = $enabled ? $briefing->for($user) : ['greeting' => '', 'signals' => []];
        $visible = $enabled && $briefing->visibleTo($user, $data);

        return response()->json(['visible' => $visible, 'enabled' => $enabled, 'greeting' => $data['greeting'], 'signals' => $visible ? $data['signals'] : []]);
    }

    public function briefingSeen(Request $request): JsonResponse
    {
        DynaUserSetting::updateOrCreate(['user_id' => $request->user()->id], ['briefing_seen_on' => now('Asia/Manila')->toDateString()]);

        return response()->json(['ok' => true]);
    }

    /** A person's own preferences only. Caps, voice on/off and confirmation mode stay with the Administrator. */
    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'briefing_enabled' => ['sometimes', 'boolean'],
            'voice_id' => ['sometimes', Rule::in(array_keys(config('dyna.voices')))],
        ]);

        $setting = DynaUserSetting::firstOrNew(['user_id' => $request->user()->id]);
        $setting->fill($data)->save();

        return response()->json(array_intersect_key(
            ['briefing_enabled' => (bool) $setting->briefing_enabled, 'voice_id' => $this->access->voiceId($request->user())],
            $data,
        ));
    }

    public function conversations(Request $request): JsonResponse
    {
        return response()->json($this->conversationList($request->user()));
    }

    public function show(Request $request, DynaConversation $conversation): JsonResponse
    {
        $this->own($request->user(), $conversation);

        return response()->json([
            'id' => $conversation->id,
            'title' => $conversation->title,
            'messages' => $conversation->messages->map(fn (DynaMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'steps' => collect($m->tool_calls ?? [])->pluck('name')->values(),
                'blocks' => $m->blocks ?? [],
                'created_at' => $m->created_at,
            ]),
        ]);
    }

    public function rename(Request $request, DynaConversation $conversation): JsonResponse
    {
        $this->own($request->user(), $conversation);
        $data = $request->validate(['title' => ['required', 'string', 'max:120']]);
        $conversation->update(['title' => $data['title']]);

        return response()->json(['id' => $conversation->id, 'title' => $conversation->title]);
    }

    /** Deletes the user's OWN chat history only; Dyna never deletes business records. */
    public function destroy(Request $request, DynaConversation $conversation): JsonResponse
    {
        $this->own($request->user(), $conversation);
        $conversation->delete();

        return response()->json(['deleted' => true]);
    }

    public function feedback(Request $request, DynaMessage $message): JsonResponse
    {
        $user = $request->user();
        abort_unless($message->role === 'assistant' && $message->conversation?->user_id === $user->id, 404);
        $data = $request->validate(['rating' => ['required', Rule::in(['up', 'down'])]]);

        DB::table('dyna_feedback')->updateOrInsert(
            ['user_id' => $user->id, 'dyna_message_id' => $message->id],
            ['rating' => $data['rating'], 'updated_at' => now(), 'created_at' => now()],
        );

        return response()->json(['rating' => $data['rating']]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'conversation_id' => ['nullable', 'integer'],
            'message' => ['required', 'string', 'max:4000'],
            'page_context' => ['nullable', 'array'],
            'page_context.route' => ['nullable', 'string', 'max:120'],
            'page_context.title' => ['nullable', 'string', 'max:150'],
            'page_context.facts' => ['nullable', 'array', 'max:20'],
            'page_context.facts.*' => ['nullable', 'string', 'max:200'],
        ]);
    }

    private function conversationFor(User $user, array $data): DynaConversation
    {
        if (! empty($data['conversation_id'])) {
            return DynaConversation::where('user_id', $user->id)->findOrFail($data['conversation_id']);
        }

        return DynaConversation::create(['user_id' => $user->id, 'title' => (string) str($data['message'])->limit(60)]);
    }

    private function own(User $user, DynaConversation $conversation): void
    {
        abort_unless($conversation->user_id === $user->id, 404);
    }

    private function conversationList(User $user): array
    {
        return DynaConversation::where('user_id', $user->id)
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get(['id', 'title', 'updated_at'])
            ->all();
    }
}
