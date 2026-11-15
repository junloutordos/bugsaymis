<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\HelpCenterService;

/** Describes what an Atlas module is for, who uses it and where to find it. */
class ExplainModuleTool implements DynaTool
{
    public function __construct(private readonly HelpCenterService $help) {}

    public function name(): string { return 'explain_module'; }

    public function description(): string
    {
        return 'Explains what one Atlas module is for, who can use it and where to open it. Use it when the user asks '
             . '"what is X" or "what does X do". Only covers modules the user is allowed to use.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['module'],
            'properties' => [
                'module' => ['type' => 'string', 'description' => 'The module or feature name, such as "leave applications" or "payroll".'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $term = trim((string) ($input['module'] ?? ''));
        $none = ['note' => "That module isn't available for your account, or isn't documented yet."];
        if ($term === '') {
            return $none;
        }

        $hits = $this->help->search($user, $term, false, 1);
        $module = $hits ? $this->help->find($hits[0]['slug']) : null;
        if (! $module) {
            return $none;
        }

        $article = $this->help->article($user, $module);

        $flow = $article['flow'] ? [['type' => 'flow', 'title' => $article['title'].': who acts, in order', 'stages' => array_values($article['flow'])]] : [];

        return [
            'name' => $article['title'],
            'purpose' => $article['summary'],
            'overview' => array_values($article['overview']),
            'who_can_use' => array_values($article['audience']),
            'where_to_find' => $article['url'],
            'approval_flow' => array_values($article['flow']),
        ] + ($flow ? ['ui' => $flow] : []);
    }
}
