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
 */
class HelpCenterService
{
    /** @var array<string,array>|null */
    private static ?array $modules = null;

    /** @var array<int,array>|null */
    private static ?array $groups = null;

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
    public function article(User $user, array $module): array
    {
        $allowed = $this->canAccess($user, $module);
        $url = ($allowed && ! empty($module['route']) && Route::has($module['route']))
            ? route($module['route'])
            : null;

        $related = [];
        foreach ($module['related'] ?? [] as $slug) {
            if ($r = $this->find($slug)) {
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
