<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Help Center content: loads the module articles under resources/help/,
 * filters them to what a user can access, and runs the search.
 *
 * Each resources/help/*.php file (other than _groups.php) returns a list of
 * articles with: slug, title, group, icon (a name exported by
 * Components/Help/helpIcons.js), summary, keywords[], access{permissions[],
 * roles[]} (any match opens it; empty = everyone), route? (named route for the
 * "Open" button), audience[], overview[], tasks[{id,title,who?,steps[],tip?}],
 * flow[]?, problems[{q,a}], related[] (slugs) and updated (Y-m-d).
 * HelpCenterTest enforces this shape and that every route name exists.
 *
 * In-page guide fields (all optional): routes[] (route-name patterns matched with
 * Str::is — the "i" button on those pages opens this article), page_tasks{pattern=>
 * task id} (task opened first on that page), public (true = safe to show signed-out
 * visitors, student-portal users and kiosks) and tours[{id,title,summary?,routes?[],
 * steps[{target,title,body}]}] where target is a data-help="…" anchor on the page.
 */
class HelpCenterService
{
    /** @var array<string,array>|null */
    private static ?array $modules = null;

    /** @var array<int,array>|null */
    private static ?array $groups = null;

    /** @var array<int,array{0:string,1:string,2:int}>|null [pattern, slug, specificity] */
    private static ?array $routeIndex = null;

    public function groups(): array
    {
        return self::$groups ??= require resource_path('help/_groups.php');
    }

    /** All articles keyed by slug, in group order then file order. */
    public function all(): array
    {
        if (self::$modules !== null) {
            return self::$modules;
        }

        $order = array_flip(array_column($this->groups(), 'id'));
        $modules = [];
        foreach (glob(resource_path('help/*.php')) as $file) {
            if (str_starts_with(basename($file), '_')) {
                continue;
            }
            foreach (require $file as $m) {
                $modules[$m['slug']] = $m;
            }
        }

        uasort($modules, fn ($a, $b) => ($order[$a['group']] ?? 99) <=> ($order[$b['group']] ?? 99));

        return self::$modules = $modules;
    }

    public function find(string $slug): ?array
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * A module is available when the user holds any listed permission or any
     * listed role. An article with neither is open to every signed-in user.
     * Administrators see everything.
     */
    public function canAccess(User $user, array $module): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $permissions = $module['access']['permissions'] ?? [];
        $roles = $module['access']['roles'] ?? [];

        if (! $permissions && ! $roles) {
            return true;
        }

        return ($permissions && $user->hasAnyPermission($permissions))
            || ($roles && $user->hasAnyRole($roles));
    }

    /**
     * Navigation tree: groups with their modules. Restricted modules (ones the
     * user can't open) are only included when $showAll is true.
     */
    public function tree(User $user, bool $showAll): array
    {
        $byGroup = [];
        foreach ($this->all() as $m) {
            $allowed = $this->canAccess($user, $m);
            if (! $allowed && ! $showAll) {
                continue;
            }
            $byGroup[$m['group']][] = [
                'slug'       => $m['slug'],
                'title'      => $m['title'],
                'icon'       => $m['icon'],
                'summary'    => $m['summary'],
                'restricted' => ! $allowed,
            ];
        }

        $tree = [];
        foreach ($this->groups() as $g) {
            if (! empty($byGroup[$g['id']])) {
                $tree[] = [...$g, 'modules' => $byGroup[$g['id']]];
            }
        }

        return $tree;
    }

    /** Full article payload for the page, with the module URL only when the user can open it. */
    public function article(?User $user, array $module): array
    {
        $allowed = $user ? $this->canAccess($user, $module) : ! empty($module['public']);
        $url = ($user && $allowed && ! empty($module['route']) && Route::has($module['route']))
            ? route($module['route'])
            : null;

        $related = [];
        foreach ($module['related'] ?? [] as $slug) {
            $r = $this->find($slug);
            if ($r && ($user || ! empty($r['public']))) {
                $related[] = ['slug' => $r['slug'], 'title' => $r['title'], 'summary' => $r['summary']];
            }
        }

        return [
            'slug'       => $module['slug'],
            'title'      => $module['title'],
            'group'      => $module['group'],
            'icon'       => $module['icon'],
            'summary'    => $module['summary'],
            'audience'   => $module['audience'] ?? [],
            'overview'   => $module['overview'] ?? [],
            'tasks'      => $module['tasks'] ?? [],
            'flow'       => $module['flow'] ?? [],
            'problems'   => $module['problems'] ?? [],
            'related'    => $related,
            'updated'    => $module['updated'] ?? null,
            'url'        => $url,
            'restricted' => ! $allowed,
        ];
    }

    // ── In-page guide (the "i" button) ───────────────────────────────────────

    /**
     * The article that explains a page, found from its route name. When several
     * patterns match, the most specific one (longest literal prefix) wins.
     *
     * @return array{slug:string,task:?string}|null
     */
    public function forRoute(?string $routeName): ?array
    {
        if (! $routeName) {
            return null;
        }

        $best = null;
        foreach ($this->routeIndex() as [$pattern, $slug, $weight]) {
            if (Str::is($pattern, $routeName) && ($best === null || $weight > $best[2])) {
                $best = [$pattern, $slug, $weight];
            }
        }
        if (! $best) {
            return null;
        }

        $task = null;
        $taskWeight = -1;
        foreach ($this->all()[$best[1]]['page_tasks'] ?? [] as $pattern => $taskId) {
            $w = $this->specificity($pattern);
            if (Str::is($pattern, $routeName) && $w > $taskWeight) {
                $task = $taskId;
                $taskWeight = $w;
            }
        }

        return ['slug' => $best[1], 'task' => $task];
    }

    /** Light descriptor shared with every page so the "i" button knows what to open. */
    public function contextFor(?string $routeName, ?User $user): ?array
    {
        $hit = $this->forRoute($routeName);
        if (! $hit) {
            return null;
        }
        $module = $this->find($hit['slug']);
        if (! $user && empty($module['public'])) {
            return null;
        }

        return [
            'slug'        => $hit['slug'],
            'route'       => $routeName,
            'title'       => $module['title'],
            'task'        => $hit['task'],
            'updated'     => $module['updated'] ?? null,
            'tours'       => count($this->toursFor($module, $routeName)),
            'panelUrl'    => $user ? route('docs.panel', $hit['slug']) : route('help.public', $hit['slug']),
            'feedbackUrl' => route('help.feedback'),
            'fullUrl'     => $user ? route('docs.show', $hit['slug']) : null,
        ];
    }

    /** Full payload for the slide-over panel. */
    public function panel(?User $user, array $module, ?string $routeName): array
    {
        $hit = $this->forRoute($routeName);
        $task = ($hit && $hit['slug'] === $module['slug']) ? $hit['task'] : null;

        return $this->article($user, $module) + [
            'task'  => $task,
            'tours' => $this->toursFor($module, $routeName),
        ];
    }

    /** Tours that apply on the given page (a tour with no routes applies wherever the article does). */
    public function toursFor(array $module, ?string $routeName): array
    {
        $out = [];
        foreach ($module['tours'] ?? [] as $tour) {
            $routes = $tour['routes'] ?? [];
            if ($routes && ! ($routeName && Str::is($routes, $routeName))) {
                continue;
            }
            $out[] = [
                'id'      => $tour['id'],
                'title'   => $tour['title'],
                'summary' => $tour['summary'] ?? null,
                'steps'   => $tour['steps'],
            ];
        }

        return $out;
    }

    /** @return array<int,array{0:string,1:string,2:int}> */
    private function routeIndex(): array
    {
        if (self::$routeIndex !== null) {
            return self::$routeIndex;
        }
        $index = [];
        foreach ($this->all() as $m) {
            foreach ($m['routes'] ?? [] as $pattern) {
                $index[] = [$pattern, $m['slug'], $this->specificity($pattern)];
            }
        }

        return self::$routeIndex = $index;
    }

    /** Longer literal prefix = more specific; an exact name beats any wildcard. */
    private function specificity(string $pattern): int
    {
        $star = strpos($pattern, '*');

        return $star === false ? 1000 + strlen($pattern) : $star;
    }

    /**
     * Ranked search across title, keywords, summary, task titles, steps and
     * problems. Returns at most $limit hits, each with the best matching
     * snippet so the page can show why it matched.
     */
    public function search(User $user, string $query, bool $showAll, int $limit = 12): array
    {
        $terms = array_values(array_filter(
            preg_split('/\s+/', Str::lower(trim($query))),
            fn ($t) => mb_strlen($t) >= 2,
        ));
        if (! $terms) {
            return [];
        }

        $hits = [];
        foreach ($this->all() as $m) {
            $allowed = $this->canAccess($user, $m);
            if (! $allowed && ! $showAll) {
                continue;
            }

            $score = 0;
            $snippet = null;
            $title = Str::lower($m['title']);
            $keywords = Str::lower(implode(' ', $m['keywords'] ?? []));
            $summary = Str::lower($m['summary']);

            foreach ($terms as $t) {
                $matched = false;
                if (str_contains($title, $t)) {
                    $score += 10;
                    $matched = true;
                }
                if (str_contains($keywords, $t)) {
                    $score += 6;
                    $matched = true;
                }
                if (str_contains($summary, $t)) {
                    $score += 3;
                    $matched = true;
                }
                foreach ($this->sections($m) as [$label, $text, $anchor]) {
                    if (str_contains(Str::lower($text), $t)) {
                        $score += 2;
                        $matched = true;
                        $snippet ??= ['label' => $label, 'text' => Str::limit($text, 140), 'anchor' => $anchor];
                    }
                }
                if (! $matched) {
                    // every term must match somewhere
                    continue 2;
                }
            }

            $hits[] = [
                'slug'       => $m['slug'],
                'title'      => $m['title'],
                'group'      => $m['group'],
                'icon'       => $m['icon'],
                'summary'    => $m['summary'],
                'snippet'    => $snippet,
                'restricted' => ! $allowed,
                'score'      => $score,
            ];
        }

        usort($hits, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['title'], $b['title']));

        return array_slice($hits, 0, $limit);
    }

    /** @return array<int,array{0:string,1:string,2:?string}> [label, text, anchor] */
    private function sections(array $m): array
    {
        $out = [];
        foreach ($m['overview'] ?? [] as $p) {
            $out[] = ['Overview', $p, null];
        }
        foreach ($m['tasks'] ?? [] as $t) {
            $out[] = [$t['title'], $t['title'].' '.implode(' ', $t['steps'] ?? []).' '.($t['tip'] ?? ''), $t['id']];
        }
        foreach ($m['problems'] ?? [] as $p) {
            $out[] = [$p['q'], $p['q'].' '.$p['a'], 'problems'];
        }

        return $out;
    }
}
