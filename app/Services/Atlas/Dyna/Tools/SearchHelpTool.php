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

        $hits = $this->findArticles($user, $query);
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

    /**
     * People (and models) ask whole questions, but HelpCenterService::search needs EVERY word to appear in an article, so a
     * natural question finds nothing. Try the full query first, then fall back to ranking articles by how many of the
     * meaningful words they match, ignoring question filler. Access filtering still comes from the help service.
     *
     * @return array<int, array> hits in HelpCenterService::search format
     */
    private function findArticles(User $user, string $query): array
    {
        $strict = $this->help->search($user, $query, false, 3);
        if ($strict) {
            return $strict;
        }

        $terms = array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)),
            fn ($t) => mb_strlen($t) >= 3 && ! in_array($t, self::FILLER, true),
        )));
        if (! $terms) {
            return [];
        }

        $ranked = [];
        foreach ($terms as $term) {
            foreach ($this->help->search($user, $term, false, 12) as $hit) {
                $ranked[$hit['slug']] ??= ['hit' => $hit, 'matched' => 0, 'score' => 0];
                $ranked[$hit['slug']]['matched']++;
                $ranked[$hit['slug']]['score'] += $hit['score'];
            }
        }

        // One meaningful word is enough only when that is all they asked; otherwise at least two must match.
        $needed = count($terms) === 1 ? 1 : 2;
        $ranked = array_filter($ranked, fn ($r) => $r['matched'] >= $needed);
        uasort($ranked, fn ($a, $b) => [$b['matched'], $b['score']] <=> [$a['matched'], $a['score']]);

        return array_map(fn ($r) => $r['hit'], array_slice($ranked, 0, 3));
    }

    /** Words that carry no topic, in English and Filipino. */
    private const FILLER = [
        'how', 'the', 'and', 'for', 'you', 'can', 'does', 'did', 'what', 'where', 'when', 'which', 'who', 'why', 'with',
        'this', 'that', 'there', 'are', 'was', 'were', 'will', 'would', 'should', 'could', 'have', 'has', 'about', 'into',
        'from', 'your', 'our', 'any', 'some', 'work', 'works', 'need', 'want', 'steps', 'step', 'please', 'tell', 'show',
        'paano', 'mag', 'ang', 'ako', 'ako', 'ko', 'mo', 'ba', 'po', 'naman', 'ito', 'para', 'ilan', 'ano', 'saan', 'kung',
    ];
}
