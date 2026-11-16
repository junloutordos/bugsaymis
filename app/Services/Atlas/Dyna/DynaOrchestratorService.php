<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaMessage;
use App\Models\User;

class DynaOrchestratorService
{
    private const MAX_TOOL_TURNS = 5;

    public function __construct(
        private readonly DynaToolRegistry $tools,
        private readonly DynaBedrockClientFactory $clientFactory,
        private readonly DynaPromptBuilder $prompts = new DynaPromptBuilder(),
        private readonly ?DynaUsageMeter $meter = null,
    ) {}

    public function reply(User $user, DynaConversation $conversation, string $userMessage, ?array $pageContext = null): string
    {
        return $this->run($user, $conversation, $userMessage, $pageContext, null, false)->content;
    }

    /**
     * Same loop as reply(), but the model answer is streamed. $emit(string $type, array $data) receives
     * `token` {text}, `tool_start` {name} and `tool_end` {name} as they happen; the saved assistant message
     * is returned so the caller can report its id.
     *
     * @param  callable(string, array): void  $emit
     */
    public function replyStreaming(User $user, DynaConversation $conversation, string $userMessage, ?array $pageContext, callable $emit, bool $voice = false): DynaMessage
    {
        return $this->run($user, $conversation, $userMessage, $pageContext, $emit, $voice);
    }

    private function run(User $user, DynaConversation $conversation, string $userMessage, ?array $pageContext, ?callable $emit, bool $voice): DynaMessage
    {
        // Build history BEFORE persisting the current message — historyAsBedrockMessages()
        // lazy-loads $conversation->messages from the DB, so creating the row first would
        // make the current message get queried back as "history" and then appended a second
        // time below, sending it to the model twice on every single turn.
        $meter = $this->meter ?? app(DynaUsageMeter::class);
        $meter->assertCanAsk($user); // throws DynaCapReachedException before any model call or stored message

        $client = $this->clientFactory->make();
        $messages = $this->historyAsBedrockMessages($conversation);
        $conversation->touch(); // a chat continued today belongs at the top of the history
        $messages[] = ['role' => 'user', 'content' => [['text' => $userMessage]]];

        DynaMessage::create([
            'dyna_conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => $userMessage,
            'created_at' => now(),
        ]);

        $systemPrompt = $this->prompts->build($user, $pageContext, $voice);
        $tools = $this->tools->forUser($user);
        $toolConfig = $tools->toBedrockToolConfig();
        $toolCallLog = [];
        $cards = []; // blocks (guide, table, metrics...) tools asked Atlas to draw for this answer
        $privacy = app(DynaPrivacy::class);
        $private = []; // private strings (students' names, numbers...) that must not be spoken
        $meter->record($user, 0, 0, 1);
        app(Actions\DynaActionService::class)->forConversation($conversation->id);

        for ($turn = 0; $turn < self::MAX_TOOL_TURNS; $turn++) {
            $request = array_filter([
                'modelId' => config('services.bedrock.dyna_model_id') ?: config('services.bedrock.inference_profile_id'),
                'system' => [['text' => $systemPrompt]],
                'messages' => $messages,
                // Bedrock rejects an empty tools list, so a user with no usable tools gets no toolConfig at all.
                'toolConfig' => $toolConfig['tools'] ? $toolConfig : null,
                'inferenceConfig' => ['maxTokens' => 2048],
            ], fn ($v) => $v !== null);

            if ($emit) {
                [$assistantContent, $usage] = $this->consumeStream($client->converseStream($request)['stream'], $emit);
            } else {
                $result = $client->converse($request);
                $assistantContent = $result['output']['message']['content'];
                $usage = $result['usage'] ?? [];
            }

            // Some models (OpenAI's) report prompt-cache tokens separately from inputTokens; they are still input.
            $meter->record(
                $user,
                (int) ($usage['inputTokens'] ?? 0) + (int) ($usage['cacheReadInputTokens'] ?? 0) + (int) ($usage['cacheWriteInputTokens'] ?? 0),
                (int) ($usage['outputTokens'] ?? 0),
            );

            // The AWS SDK decodes Bedrock's JSON with associative arrays, so a zero-arg tool
            // call's toolUse.input comes back as {} -> [] — the same empty-array-vs-object
            // ambiguity fixed elsewhere in this class. Re-sending that [] as history on the
            // next turn gets rejected by Nova's validator ("not a valid document type"), so
            // it's normalized to an object here — only in the copy stored as history, not in
            // $assistantContent itself, since execute() below expects a plain array.
            $messages[] = ['role' => 'assistant', 'content' => array_map(function ($block) {
                if (isset($block['toolUse']['input']) && is_array($block['toolUse']['input']) && empty($block['toolUse']['input'])) {
                    $block['toolUse']['input'] = (object) [];
                }

                return $block;
            }, $assistantContent)];

            $toolUseBlocks = array_values(array_filter($assistantContent, fn ($b) => isset($b['toolUse'])));

            if (empty($toolUseBlocks)) {
                $finalText = collect($assistantContent)->pluck('text')->filter()->implode('');
                $finalText = $this->stripThinkingTags($finalText);
                if ($voice) {
                    $finalText = $privacy->scrub($finalText, $private);
                }

                return DynaMessage::create([
                    'dyna_conversation_id' => $conversation->id,
                    'role' => 'assistant',
                    'content' => $finalText,
                    'tool_calls' => $toolCallLog ?: null,
                    'blocks' => $cards ?: null,
                    'created_at' => now(),
                ]);
            }

            $toolResultBlocks = [];
            foreach ($toolUseBlocks as $block) {
                $toolUse = $block['toolUse'];
                $output = $tools->execute($toolUse['name'], $toolUse['input'] ?? [], $user);
                $drawnForPrivacy = is_array($output) && isset($output['ui']) && is_array($output['ui']) ? (array_is_list($output['ui']) ? $output['ui'] : [$output['ui']]) : [];
                if (is_array($output)) {
                    $private = array_values(array_unique(array_merge($private, $privacy->collect($output, $drawnForPrivacy))));
                }

                // A tool can hand Atlas a card to draw (a step-by-step guide, a table...). The person sees the card; the model
                // is told so and is not fed the card's payload, which keeps answers short and the numbers exact.
                if (is_array($output) && isset($output['ui']) && is_array($output['ui'])) {
                    $drawn = array_is_list($output['ui']) ? $output['ui'] : [$output['ui']];
                    unset($output['ui']);
                    $types = implode(', ', array_unique(array_column($drawn, 'type')));
                    $output['shown_to_user'] = "A card was shown to the user ({$types}). Do not repeat its contents: add a one-sentence lead-in, the key takeaway and the next step.";
                    foreach ($drawn as $card) {
                        $cards[] = $card;
                        if ($emit) {
                            $emit('block', $card);
                        }
                    }
                }

                if ($emit) {
                    $emit('tool_end', ['name' => $toolUse['name']]);
                    // An action tool prepared something for the user to confirm: hand the card to the client.
                    if (is_array($output) && isset($output['pending_action_id'])) {
                        $emit('action', $output);
                    }
                    if (is_array($output) && isset($output['navigate'])) {
                        $emit('navigate', $output['navigate']);
                    }
                }

                $toolCallLog[] = ['name' => $toolUse['name'], 'input' => $toolUse['input'] ?? [], 'result' => $output];
                if (is_array($output)) {
                    $output = $privacy->forModel($output, $voice); // in a voice session the model never sees students' private details
                }

                // Some tools legitimately return a bare list (e.g. get_attention_items with
                // nothing flagged returns []). array_is_list() is true for both a populated
                // list AND an empty array, so this also covers the empty case — Nova's
                // Converse validator requires toolResult.content[].json to be a JSON object,
                // not an array, so any bare list gets wrapped rather than passed through raw.
                $json = is_array($output) && array_is_list($output) ? ['items' => $output] : $output;

                $toolResultBlocks[] = ['toolResult' => [
                    'toolUseId' => $toolUse['toolUseId'],
                    'content' => [['json' => $json]],
                ]];
            }

            $messages[] = ['role' => 'user', 'content' => $toolResultBlocks];
        }

        $fallback = "I wasn't able to complete that within the allowed number of tool calls — try narrowing the question.";

        if ($emit) {
            $emit('token', ['text' => $fallback]);
        }

        return DynaMessage::create([
            'dyna_conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => $fallback,
            'blocks' => $cards ?: null,
            'tool_calls' => $toolCallLog ?: null,
            'created_at' => now(),
        ]);
    }

    /**
     * Folds a ConverseStream event stream into the same content blocks a non-streamed reply returns, emitting
     * text tokens (minus <thinking>) and tool_start as they arrive.
     *
     * @param  iterable<array>  $events
     * @param  callable(string, array): void  $emit
     * @return array{0: array<int, array>, 1: array} [content blocks, usage]
     */
    private function consumeStream(iterable $events, callable $emit): array
    {
        $blocks = [];
        $usage = [];
        $filter = new DynaThinkingFilter();

        foreach ($events as $event) {
            if (isset($event['contentBlockStart'])) {
                $i = $event['contentBlockStart']['contentBlockIndex'] ?? 0;
                $tool = $event['contentBlockStart']['start']['toolUse'] ?? null;
                if ($tool) {
                    $blocks[$i] = ['toolUseId' => $tool['toolUseId'], 'name' => $tool['name'], 'json' => ''];
                    $emit('tool_start', ['name' => $tool['name']]);
                }
            } elseif (isset($event['contentBlockDelta'])) {
                $i = $event['contentBlockDelta']['contentBlockIndex'] ?? 0;
                $delta = $event['contentBlockDelta']['delta'] ?? [];
                if (isset($delta['text'])) {
                    $blocks[$i]['text'] = ($blocks[$i]['text'] ?? '').$delta['text'];
                    $visible = $filter->feed($delta['text']);
                    if ($visible !== '') {
                        $emit('token', ['text' => $visible]);
                    }
                } elseif (isset($delta['toolUse']['input'])) {
                    $blocks[$i]['json'] = ($blocks[$i]['json'] ?? '').$delta['toolUse']['input'];
                }
            } elseif (isset($event['metadata']['usage'])) {
                $usage = $event['metadata']['usage'];
            }
        }

        $rest = $filter->flush();
        if ($rest !== '') {
            $emit('token', ['text' => $rest]);
        }

        ksort($blocks);
        $content = [];
        foreach ($blocks as $b) {
            if (isset($b['toolUseId'])) {
                $content[] = ['toolUse' => [
                    'toolUseId' => $b['toolUseId'],
                    'name' => $b['name'],
                    'input' => $b['json'] === '' ? [] : (json_decode($b['json'], true) ?? []),
                ]];
            } elseif (($b['text'] ?? '') !== '') {
                $content[] = ['text' => $b['text']];
            }
        }

        return [$content, $usage];
    }

    /**
     * Amazon Nova inlines its chain-of-thought directly in the text output as
     * <thinking>...</thinking>, rather than a separate content block the way gpt-oss's
     * reasoningContent does — strip it so users only see the actual answer. A response
     * truncated by maxTokens can leave an unclosed <thinking> tag with no real answer after
     * it; that's stripped too (falling back to a friendly message) rather than shown raw.
     */
    private function stripThinkingTags(string $text): string
    {
        $text = preg_replace('/<thinking>.*?<\/thinking>/is', '', $text);
        $text = preg_replace('/<thinking>.*/is', '', $text);
        $text = trim($text);

        return $text !== ''
            ? $text
            : "Dyna's response got cut off — try asking again, or narrow the question.";
    }

    /**
     * The saved chat as the model should see it. Bedrock needs roles that strictly alternate, but a turn that died
     * (Stop, a dropped connection, a throttled call) leaves a user message with no answer; replaying it would make
     * every later message in that chat fail. So a user message is only replayed when an answer follows it.
     */
    private function historyAsBedrockMessages(DynaConversation $conversation): array
    {
        $messages = $conversation->messages->values();
        $out = [];

        foreach ($messages as $i => $m) {
            if ($m->role === 'user' && ($messages[$i + 1]->role ?? null) !== 'assistant') {
                continue;
            }

            $out[] = ['role' => $m->role, 'content' => [['text' => $m->content]]];
        }

        return $out;
    }
}
