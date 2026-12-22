<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Models\User;
use Illuminate\Support\Collection;

/** The rating chain as HR sees it: a tree of rater positions, and what needs attention. */
class RatingChainOverview
{
    private const ROOT = 'campus_director';

    private const FIXED_LABELS = [
        'teaching' => 'Teaching load', 'research' => 'Research load',
        'committee_chair' => 'Committee chairs', 'committee_member' => 'Committee members',
    ];

    private Collection $rules;
    private Collection $designations;
    private Collection $categories;
    private Collection $holderIds;
    private Collection $names;

    public function nodes(AcademicTerm $term): array
    {
        return $this->build($term)[0];
    }

    public function health(AcademicTerm $term): array
    {
        [$nodes, $loops] = $this->build($term);

        $vacant = collect($nodes)->where('vacant', true)->pluck('title')->values()->all();

        $twoHolders = collect($nodes)
            ->filter(fn ($n) => count($n['holders']) > 1 && preg_match('/^(campus_director$|designation:|role:)/', $n['key']))
            ->map(fn ($n) => $n['title'] . ' (' . implode(', ', $n['holders']) . ')')->values()->all();

        $noRule = $this->designations->only($this->holderIds->keys()->all())
            ->filter(fn ($d) => $d->is_active && ! $this->ruleFor($d))
            ->pluck('name')->sort()->values()->all();

        $selfRated = collect($nodes)->keyBy('key')->filter(function ($n) use ($nodes) {
            $parent = collect($nodes)->firstWhere('key', $n['parent_key']);

            return $parent && array_intersect($n['holders'], $parent['holders']);
        })->pluck('title')->values()->all();

        return [
            'vacant' => $vacant,
            'two_holders' => $twoHolders,
            'no_rule' => $noRule,
            'loops' => $loops,
            'self_escalations' => $selfRated,
            'no_rater' => collect($nodes)->firstWhere('key', self::ROOT)['holders']
                ? []
                : ['No one holds the Campus Director (OCD) role'],
            'stranded_rows' => $this->strandedRows(),
            'unmapped_plans' => LegacyRaterText::unmapped()->count(),
        ];
    }

    /** Rows on submitted IPCRs that nobody can rate: no rater, or the rater is no longer active. */
    private function strandedRows(): array
    {
        $rating = app(RowRatingService::class);
        $active = User::where('status', '<>', 'inactive')->pluck('id')->flip();

        return IpcrV2Record::with('user')->where('rating_rules_version', 2)->where('status', IpcrV2WorkflowService::STATUS_FOR_RATING)->get()
            ->flatMap(fn ($record) => $rating->openRows($record)
                ->filter(fn ($item) => $item->rater_id === null || ! $active->has($item->rater_id))
                ->map(fn ($item) => "{$record->user?->name}: {$item->label}"))
            ->values()->all();
    }

    /** @return array{0: list<array>, 1: list<string>} the nodes, and positions whose rules form a loop */
    private function build(AcademicTerm $term): array
    {
        $this->rules = IpcrRaterRule::where('is_active', true)->where('match_type', '<>', 'work_plan')->get();
        $this->designations = Designation::all()->keyBy('id');
        $this->categories = DesignationCategory::pluck('name', 'id');
        $this->holderIds = LoadAssignment::where('academic_term_id', $term->id)->whereNotNull('designation_id')
            ->whereIn('user_id', User::where('status', '<>', 'inactive')->select('id'))
            ->orderBy('id')->get(['designation_id', 'user_id'])
            ->groupBy('designation_id')->map(fn ($g) => $g->pluck('user_id')->unique()->values());
        $this->names = User::whereIn('id', $this->holderIds->flatten())->pluck('name', 'id');

        $keys = collect([self::ROOT]);
        foreach ($this->rules as $rule) {
            if ($key = $this->keyFor($rule)) {
                $keys->push($key);
            }
        }

        // Add every rater of a rater, so each node has a parent to hang from.
        $keys = $keys->unique()->values();
        for ($i = 0; $i < $keys->count(); $i++) {
            $parent = $this->parentKey($keys[$i]);
            if ($parent && ! $keys->contains($parent)) {
                $keys->push($parent);
            }
        }

        $parents = $keys->mapWithKeys(fn ($key) => [$key => $this->parentKey($key)])->all();
        $loops = [];
        foreach ($keys as $key) {
            $seen = [];
            for ($at = $key; $at !== null; $at = $parents[$at] ?? null) {
                if (isset($seen[$at])) {
                    $loops[] = $this->title($at);
                    $parents[$at] = self::ROOT;
                    break;
                }
                $seen[$at] = true;
            }
        }

        $nodes = $keys->map(function ($key) use ($term, $parents, $keys) {
            $holders = $this->holders($key, $term);

            return [
                'key' => $key,
                'title' => $this->title($key),
                'holders' => $holders,
                'parent_key' => $parents[$key],
                'rates' => $this->rates($key, $keys),
                'vacant' => $holders === [] && ! in_array($key, ['committee_chair', 'supervisor'], true),
            ];
        })->sortBy('title')->values()->all();

        return [$nodes, array_values(array_unique($loops))];
    }

    private function keyFor(IpcrRaterRule $rule): ?string
    {
        return match ($rule->rater_type) {
            'campus_director', 'academic_unit_head', 'committee_chair' => $rule->rater_type,
            'designation', 'role', 'user' => "{$rule->rater_type}:{$rule->rater_ref}",
            'supervisor' => 'supervisor',
            default => null,
        };
    }

    private function parentKey(string $key): ?string
    {
        if ($key === self::ROOT) {
            return null;
        }

        [$type, $ref] = array_pad(explode(':', $key, 2), 2, null);

        $rule = match ($type) {
            'designation' => ($d = $this->designations->get((int) $ref)) ? $this->ruleFor($d) : null,
            'academic_unit_head' => $this->rules->first(fn ($r) => $r->match_type === 'designation_category'
                && $this->categories->get($r->match_id) === 'Academic Unit Head'),
            'committee_chair' => $this->rules->firstWhere('match_type', 'committee_chair'),
            default => null,
        };

        // Without a rule these are rated by each person's own primary supervisor, not by the Director.
        if (! $rule && in_array($type, ['designation', 'academic_unit_head', 'committee_chair'], true)) {
            return 'supervisor';
        }

        $parent = $rule ? $this->keyFor($rule) : null;

        return $parent === null || $parent === $key ? self::ROOT : $parent;
    }

    private function ruleFor(Designation $designation): ?IpcrRaterRule
    {
        return $this->rules->first(fn ($r) => $r->match_type === 'designation' && $r->match_id === $designation->id)
            ?? $this->rules->first(fn ($r) => $r->match_type === 'designation_category' && $r->match_id === $designation->designation_category_id);
    }

    private function title(string $key): string
    {
        [$type, $ref] = array_pad(explode(':', $key, 2), 2, null);

        return match ($type) {
            'campus_director' => 'Campus Director',
            'supervisor' => 'Primary supervisor',
            'academic_unit_head' => 'Academic Unit Heads',
            'committee_chair' => 'Committee chairs',
            'role' => (string) $ref,
            'designation' => $this->designations->get((int) $ref)?->name ?? 'Unknown position',
            'user' => User::whereKey($ref)->value('name') ?? 'Unknown person',
            default => $key,
        };
    }

    private function holders(string $key, AcademicTerm $term): array
    {
        [$type, $ref] = array_pad(explode(':', $key, 2), 2, null);
        $active = fn () => User::where('status', '<>', 'inactive');

        return match ($type) {
            'campus_director' => User::havingRole('OCD')->where('status', '<>', 'inactive')->orderBy('name')->pluck('name')->all(),
            'role' => User::havingRole($ref)->where('status', '<>', 'inactive')->orderBy('name')->pluck('name')->all(),
            'user' => $active()->whereKey($ref)->pluck('name')->all(),
            'designation' => collect($this->holderIds->get((int) $ref))->map(fn ($id) => $this->names[$id])->sort()->values()->all(),
            'academic_unit_head' => $active()->whereIn('id', AcademicUnit::active()->where('school_year_id', $term->school_year_id)->whereNotNull('head_user_id')->select('head_user_id'))->orderBy('name')->pluck('name')->all(),
            default => [],
        };
    }

    private function rates(string $key, Collection $keys): array
    {
        return $this->rules
            ->filter(fn ($r) => $this->keyFor($r) === $key)
            ->map(function ($r) use ($keys) {
                if ($r->match_type === 'designation') {
                    // A position that is itself on the map already shows as a child.
                    return $keys->contains("designation:{$r->match_id}") ? null : $this->designations->get($r->match_id)?->name;
                }
                if ($r->match_type === 'designation_category') {
                    return $this->categories->get($r->match_id);
                }

                return self::FIXED_LABELS[$r->match_type] ?? null;
            })
            ->filter()->sort()->values()->all();
    }
}
