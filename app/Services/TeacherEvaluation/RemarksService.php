<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Result;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;

class RemarksService
{
    private const TOOL = 'record_remarks';
    private const MAX_COMMENTS = 150;
    private const MAX_COMMENT_CHARS = 400;

    private const SYSTEM_PROMPT = <<<'TXT'
You summarize anonymous student feedback about one teacher for the school's Curriculum and Instruction Division.
Write two short formal paragraphs: "positive_remarks" (strengths students consistently mention) and "suggestions" (improvement themes).
Student comments may be in English, Filipino or Bisaya; always write in clear, formal English.
Rules: base every statement only on the comments; never quote a student word for word; never mention or guess any student's identity;
do not invent facts; ignore insulting or non-substantive comments; keep each paragraph under 90 words;
if there are no improvement suggestions, return an empty string for "suggestions".
TXT;

    public function __construct(private DynaBedrockClientFactory $bedrock, private ModerationService $moderation) {}

    public function draft(Result $result): Result
    {
        $comments = $this->moderation->visibleComments($result);
        if (! $result->comments_visible_to_teacher || (! $comments['strengths'] && ! $comments['suggestions'])) {
            $result->update(['remarks_positive' => null, 'remarks_suggestions' => null, 'remarks_status' => 'none']);

            return $result;
        }

        try {
            $response = $this->bedrock->make()->converse([
                'modelId' => config('services.bedrock.inference_profile_id'),
                'system' => [['text' => self::SYSTEM_PROMPT]],
                'messages' => [['role' => 'user', 'content' => [['text' => $this->prompt($comments)]]]],
                'toolConfig' => [
                    'tools' => [['toolSpec' => [
                        'name' => self::TOOL,
                        'description' => 'Record the consolidated remarks for the teacher.',
                        'inputSchema' => ['json' => [
                            'type' => 'object',
                            'properties' => [
                                'positive_remarks' => ['type' => 'string'],
                                'suggestions' => ['type' => 'string'],
                            ],
                            'required' => ['positive_remarks', 'suggestions'],
                        ]],
                    ]]],
                    'toolChoice' => ['tool' => ['name' => self::TOOL]],
                ],
                'inferenceConfig' => ['maxTokens' => 1024, 'temperature' => 0.2],
            ]);
        } catch (\Throwable $e) {
            logger()->error('Teacher evaluation remarks draft failed', ['result_id' => $result->id, 'error' => $e->getMessage()]);
            throw new \RuntimeException('Remarks drafting is unavailable right now. You can write the remarks manually.', 0, $e);
        }

        $input = [];
        foreach ($response['output']['message']['content'] ?? [] as $block) {
            if (isset($block['toolUse']['input'])) {
                $input = (array) $block['toolUse']['input'];
                break;
            }
        }

        $result->update([
            'remarks_positive' => $this->clean($input['positive_remarks'] ?? null),
            'remarks_suggestions' => $this->clean($input['suggestions'] ?? null),
            'remarks_status' => 'draft',
        ]);

        return $result;
    }

    public function save(Result $result, ?string $positive, ?string $suggestions): void
    {
        $result->update([
            'remarks_positive' => $this->clean($positive),
            'remarks_suggestions' => $this->clean($suggestions),
            'remarks_status' => 'draft',
        ]);
    }

    public function approve(Result $result): void
    {
        if ($result->remarks_positive === null && $result->remarks_suggestions === null) {
            throw new \DomainException('Write or draft the remarks before approving them.');
        }
        $result->update(['remarks_status' => 'approved']);
    }

    private function prompt(array $comments): string
    {
        $block = fn (array $list) => collect($list)->take(self::MAX_COMMENTS)
            ->map(fn ($c) => '- '.mb_substr(str_replace(["\r", "\n"], ' ', $c), 0, self::MAX_COMMENT_CHARS))->implode("\n");

        return "<strengths>\n{$block($comments['strengths'])}\n</strengths>\n\n<suggestions>\n{$block($comments['suggestions'])}\n</suggestions>";
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
