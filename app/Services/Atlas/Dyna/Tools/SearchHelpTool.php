<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\HelpCenterService;

/** Answers "how do I..." from the Help library, limited to articles the asking user may open. */
class SearchHelpTool implements DynaTool
{
    public function __construct(private readonly HelpCenterService $help) {}

    public function name(): string { return 'search_help'; }

    public function description(): string
    {
        return 'Finds Atlas help articles that explain how a module works or how to do a task, with the exact steps '
             . 'and a link to open the page. Use it for any "how do I", "where do I find" or "what happens when" '
             . 'question about Atlas. Only returns articles the user is allowed to use.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['query'],
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'What the user wants to do or understand, in plain words.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            return ['error' => 'Tell me what you want to find in the help articles.'];
        }

        $hits = $this->help->search($user, $query, false, 3);
        if (! $hits) {
            return ['note' => 'No help article covers this yet for your account.'];
        }

        $articles = [];
        foreach ($hits as $hit) {
            $module = $this->help->find($hit['slug']);
            if (! $module) {
                continue;
            }
            $article = $this->help->article($user, $module);
            $anchor = $hit['snippet']['anchor'] ?? null;

            $tasks = collect($article['tasks']);
            $best = $anchor ? $tasks->firstWhere('id', $anchor) : null;
            $chosen = collect([$best])->filter()->merge($tasks->reject(fn ($t) => $best && $t['id'] === $best['id']))->take(2);

            $articles[] = [
                'slug' => $article['slug'],
                'title' => $article['title'],
                'summary' => $article['summary'],
                'overview' => array_slice($article['overview'], 0, 2),
                'tasks' => $chosen->map(fn ($t) => [
                    'title' => $t['title'],
                    'steps' => array_values($t['steps'] ?? []),
                    'tip' => $t['tip'] ?? null,
                ])->values()->all(),
                'flow' => array_values($article['flow']),
                'url' => $article['url'],
            ];
        }

        return ['articles' => $articles];
    }
}
