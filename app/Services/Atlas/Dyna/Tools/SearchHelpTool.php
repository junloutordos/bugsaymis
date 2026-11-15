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
        $cards = [];
        foreach ($hits as $i => $hit) {
            $module = $this->help->find($hit['slug']);
            if (! $module) {
                continue;
            }
            $article = $this->help->article($user, $module);
            $allTasks = collect($article['tasks']);

            // The best article gets its WHOLE guide (every task, every step) so follow-up questions are answered from the
            // real steps; the runners-up are summarised.
            $tasks = $i === 0 ? $allTasks->take(8) : $allTasks->take(2);

            $articles[] = [
                'slug' => $article['slug'],
                'title' => $article['title'],
                'summary' => $article['summary'],
                'overview' => $i === 0 ? array_values($article['overview']) : array_slice($article['overview'], 0, 1),
                'tasks' => $tasks->map(fn ($t) => [
                    'title' => $t['title'],
                    'who' => $t['who'] ?? null,
                    'steps' => array_values($t['steps'] ?? []),
                    'tip' => $t['tip'] ?? null,
                ])->values()->all(),
                'flow' => array_values($article['flow']),
                'common_problems' => $i === 0 ? array_slice($article['problems'] ?? [], 0, 3) : [],
                'url' => $article['url'],
            ];

            if ($i === 0) {
                $best = $this->bestTask($allTasks->all(), $hit['snippet']['anchor'] ?? null, $query);
                if ($best) {
                    $cards[] = [
                        'type' => 'guide',
                        'title' => $best['title'],
                        'article' => $article['title'],
                        'summary' => $article['summary'],
                        'who' => $best['who'] ?? null,
                        'steps' => array_values($best['steps'] ?? []),
                        'tip' => $best['tip'] ?? null,
                        'url' => $article['url'],
                        'url_label' => 'Open '.$article['title'],
                        'others' => $allTasks->reject(fn ($t) => $t['title'] === $best['title'])->pluck('title')->take(6)->values()->all(),
                    ];
                }
                if (! empty($article['flow'])) {
                    $cards[] = ['type' => 'flow', 'title' => $article['title'].': who acts, in order', 'stages' => array_values($article['flow'])];
                }
            }
        }

        return ['articles' => $articles] + ($cards ? ['ui' => $cards] : []);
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

    /**
     * The guide that answers THIS question: the task whose title and steps share the most meaningful words with it (the help
     * search's own section anchor is unreliable: it points at the first section that mentions any word), else that anchor, else the first.
     */
    private function bestTask(array $tasks, ?string $anchor, string $query): ?array
    {
        if (! $tasks) {
            return null;
        }

        $terms = array_values(array_filter(
            preg_split('/[^\\p{L}\\p{N}]+/u', mb_strtolower($query)),
            fn ($t) => mb_strlen($t) >= 3 && ! in_array($t, self::FILLER, true),
        ));

        $best = null;
        $bestScore = 0;
        foreach ($tasks as $t) {
            $title = mb_strtolower($t['title']);
            $body = mb_strtolower(implode(' ', $t['steps'] ?? []));
            $score = 0;
            foreach ($terms as $term) {
                $score += (str_contains($title, $term) ? 3 : 0) + (str_contains($body, $term) ? 1 : 0);
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$t, $score];
            }
        }
        if ($best) {
            return $best;
        }

        // Nothing in the words decides it: fall back to the section the help search matched, then the first guide.
        foreach ($tasks as $t) {
            if ($anchor && ($t['id'] ?? null) === $anchor) {
                return $t;
            }
        }

        return $tasks[0];
    }

    /** Words that carry no topic, in English and Filipino. */
    private const FILLER = [
        'how', 'the', 'and', 'for', 'you', 'can', 'does', 'did', 'what', 'where', 'when', 'which', 'who', 'why', 'with',
        'this', 'that', 'there', 'are', 'was', 'were', 'will', 'would', 'should', 'could', 'have', 'has', 'about', 'into',
        'from', 'your', 'our', 'any', 'some', 'work', 'works', 'need', 'want', 'steps', 'step', 'please', 'tell', 'show',
        'paano', 'mag', 'ang', 'ako', 'ako', 'ko', 'mo', 'ba', 'po', 'naman', 'ito', 'para', 'ilan', 'ano', 'saan', 'kung',
    ];
}
