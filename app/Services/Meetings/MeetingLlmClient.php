<?php

namespace App\Services\Meetings;

use App\Services\Atlas\Dyna\DynaBedrockClientFactory;

/** One Bedrock Converse tool-use round trip, shared by the minutes, transcript-cleanup and speaker-suggestion passes. */
class MeetingLlmClient
{
    public function __construct(private DynaBedrockClientFactory $bedrock) {}

    /** @return array the tool input (empty when the model returned none) */
    public function tool(string $system, string $user, string $tool, string $description, array $schema, int $maxTokens = 5000): array
    {
        $result = $this->bedrock->make()->converse([
            'modelId' => config('services.bedrock.inference_profile_id'),
            'system' => [['text' => $system]],
            'messages' => [['role' => 'user', 'content' => [['text' => $user]]]],
            'toolConfig' => [
                'tools' => [['toolSpec' => ['name' => $tool, 'description' => $description, 'inputSchema' => ['json' => $schema]]]],
                'toolChoice' => ['tool' => ['name' => $tool]],
            ],
            'inferenceConfig' => ['maxTokens' => $maxTokens, 'temperature' => 0.2],
        ]);

        foreach ($result['output']['message']['content'] ?? [] as $block) {
            if (isset($block['toolUse']['input'])) {
                return (array) $block['toolUse']['input'];
            }
        }

        return [];
    }
}
