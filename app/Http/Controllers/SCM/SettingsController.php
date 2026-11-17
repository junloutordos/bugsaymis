<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\SCM\ScmSignatory;
use App\Models\SCM\ScmStandingRule;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\User;
use App\Services\SCM\ScmRules;
use App\Services\SCM\ScmSignatoryResolver;
use App\Services\SCM\ScmSubjectSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SettingsController extends Controller
{
    public function index(Request $request, ScmSignatoryResolver $resolver)
    {
        $schoolYears = SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']);
        $sy = $request->filled('school_year_id')
            ? $schoolYears->firstWhere('id', $request->integer('school_year_id'))
            : ($schoolYears->firstWhere('is_current', true) ?? $schoolYears->first());
        abort_unless($sy, 404, 'No school year configured.');

        return Inertia::render('SCM/Settings', [
            'schoolYears' => $schoolYears,
            'schoolYear' => ['id' => $sy->id, 'name' => $sy->name],
            'groups' => $this->groupsWithSources($sy->id),
            'strands' => Section::whereNotNull('strand')->where('strand', '!=', '')->distinct()->orderBy('strand')->pluck('strand'),
            'rules' => ScmRules::forSchoolYear($sy->id)->all(),
            'employees' => User::employees()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
                ->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'signatories' => ScmSignatory::orderBy('sort')->get(['id', 'role_key', 'base_role', 'display_name', 'title', 'mode', 'user_id', 'grade_min', 'grade_max'])
                ->map(fn ($s) => $s->toArray() + ['preview' => $resolver->preview($s)])->values(),
        ]);
    }

    public function storeGroup(Request $request)
    {
        $data = $this->validateGroup($request, true);
        DB::transaction(function () use ($data) {
            $group = ScmSubjectGroup::create([
                'school_year_id' => $data['school_year_id'], 'level_id' => $data['level_id'],
                'strand' => $data['strand'] ?? null, 'label' => $data['label'],
            ]);
            $this->syncItems($group, $data['items']);
        });

        return back()->with('success', 'Subject group saved.');
    }

    public function updateGroup(Request $request, ScmSubjectGroup $group)
    {
        $data = $this->validateGroup($request, false);
        DB::transaction(function () use ($group, $data) {
            $group->update(['level_id' => $data['level_id'], 'strand' => $data['strand'] ?? null, 'label' => $data['label']]);
            $this->syncItems($group, $data['items']);
        });

        return back()->with('success', 'Subject group updated.');
    }

    public function destroyGroup(ScmSubjectGroup $group)
    {
        $group->delete();                                  // items cascade

        return back()->with('success', 'Subject group removed.');
    }

    /** Copies the closest earlier school year's groups into the target year, skipping (level, strand) pairs that already exist. */
    public function copyForward(Request $request)
    {
        $data = $request->validate(['school_year_id' => ['required', 'integer', 'exists:school_years,id']]);
        $target = SchoolYear::findOrFail($data['school_year_id']);
        $source = SchoolYear::where('id', '!=', $target->id)->where('start_date', '<', $target->start_date)
            ->orderByDesc('start_date')->first();
        abort_unless($source, 422, 'There is no earlier school year to copy from.');

        DB::transaction(function () use ($source, $target) {
            foreach (ScmSubjectGroup::with('items')->where('school_year_id', $source->id)->get() as $old) {
                $exists = ScmSubjectGroup::where('school_year_id', $target->id)->where('level_id', $old->level_id)
                    ->where(fn ($q) => $old->strand === null ? $q->whereNull('strand') : $q->where('strand', $old->strand))->exists();
                if ($exists) {
                    continue;
                }
                $copy = ScmSubjectGroup::create([
                    'school_year_id' => $target->id, 'level_id' => $old->level_id, 'strand' => $old->strand, 'label' => $old->label,
                ]);
                $this->syncItems($copy, $old->items->map(fn ($i) => [
                    'label' => $i->label, 'patterns' => $i->patterns, 'weight' => $i->weight, 'in_smct' => $i->in_smct,
                ])->all());
            }
        });

        return back()->with('success', "Copied subject groups from {$source->name}.");
    }

    /** Builds (or refreshes) grade-sheet groups from the Subjects module for one grade level, or for all of 7–12. */
    public function syncGroups(Request $request, ScmSubjectSync $sync)
    {
        $data = $request->validate([
            'school_year_id' => ['required', 'integer', 'exists:school_years,id'],
            'level_id' => ['nullable', 'integer', 'between:7,12'],
        ]);
        $levels = isset($data['level_id']) ? [(int) $data['level_id']] : [7, 8, 9, 10, 11, 12];

        $lines = [];
        $skipped = [];
        $failed = [];
        foreach ($levels as $level) {
            try {
                $r = $sync->sync((int) $data['school_year_id'], $level);
            } catch (\Throwable $e) {
                report($e);                                 // one grade must not hide the others' result behind a 500
                $failed[] = "Grade {$level} failed: ".$e->getMessage();

                continue;
            }
            if (! $r['group']) {
                $skipped[] = "Grade {$level}";

                continue;
            }
            $line = "Grade {$level}: ".($r['added'] + $r['updated']).' columns ('.$r['added'].' new)';
            $r['orphaned'] && $line .= '; no longer in Subjects: '.implode(', ', $r['orphaned']);
            $r['unmatched'] && $line .= '; class records NOT covered: '.implode(', ', $r['unmatched']);
            $lines[] = $line;
        }
        $skipped && $lines[] = 'No subjects found for '.implode(', ', $skipped).'.';
        $lines = array_merge($lines, $failed);

        return back()->with('success', 'Synced from Subjects. '.implode(' · ', $lines));
    }

    public function updateRules(Request $request)
    {
        $keys = array_keys(ScmRules::DEFAULTS);
        $data = $request->validate(['school_year_id' => ['required', 'integer', 'exists:school_years,id']]
            + array_fill_keys(array_diff($keys, ['character_min_raters']), ['required', 'numeric', 'min:0', 'max:100'])
            // CIM 4.6 §3.4.2.2 — optional so a stale settings page (blue-green) still saves
            + ['character_min_raters' => ['sometimes', 'numeric', 'min:1', 'max:20']]);

        foreach (array_filter($keys, fn ($k) => array_key_exists($k, $data)) as $key) {
            ScmStandingRule::updateOrCreate(
                ['school_year_id' => $data['school_year_id'], 'key' => $key],
                ['value' => $data[$key]],
            );
        }

        return back()->with('success', 'Standing rules saved.');
    }

    public function updateSignatories(Request $request)
    {
        $data = $request->validate([
            'signatories' => ['present', 'array'],
            'signatories.*.role_key' => ['required', 'string', 'max:40', 'distinct'],
            'signatories.*.display_name' => ['required', 'string', 'max:255'],
            'signatories.*.title' => ['required', 'string', 'max:255'],
            'signatories.*.mode' => ['sometimes', 'in:auto,manual'],
            'signatories.*.base_role' => ['nullable', 'string', 'max:40'],
            'signatories.*.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'signatories.*.grade_min' => ['nullable', 'integer', 'between:7,12'],
            'signatories.*.grade_max' => ['nullable', 'integer', 'between:7,12', 'gte:signatories.*.grade_min'],
        ]);

        DB::transaction(function () use ($data) {
            ScmSignatory::query()->delete();
            foreach (array_values($data['signatories']) as $i => $row) {
                ScmSignatory::create($row + ['sort' => $i]);
            }
        });

        return back()->with('success', 'Signatories saved.');
    }

    /** Groups with each item's source subject names, so the admin can see what a column was built from. */
    private function groupsWithSources(int $schoolYearId)
    {
        $groups = ScmSubjectGroup::with('items')->where('school_year_id', $schoolYearId)->orderBy('level_id')->orderBy('strand')->get();
        $names = Subject::whereIn('id', $groups->flatMap(fn ($g) => $g->items->flatMap(fn ($i) => $i->subject_ids ?? []))->unique()->all())
            ->pluck('name', 'id');

        return $groups->map(function ($g) use ($names) {
            $arr = $g->toArray();
            foreach ($arr['items'] as $k => $item) {
                $arr['items'][$k]['source_names'] = collect($item['subject_ids'] ?? [])->map(fn ($id) => $names[$id] ?? null)->filter()->values()->all();
            }

            return $arr;
        })->values();
    }

    private function validateGroup(Request $request, bool $creating): array
    {
        return $request->validate([
            'school_year_id' => $creating ? ['required', 'integer', 'exists:school_years,id'] : ['sometimes', 'integer'],
            'level_id' => ['required', 'integer', 'between:7,12'],
            'strand' => ['nullable', 'string', 'max:100'],
            'label' => ['required', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.label' => ['required', 'string', 'max:100'],
            'items.*.patterns' => ['required', 'string', 'max:2000'],
            'items.*.weight' => ['required', 'numeric', 'gt:0', 'max:99'],
            'items.*.in_smct' => ['boolean'],
            'items.*.slot_key' => ['nullable', 'string', 'max:60'],
            'items.*.subject_ids' => ['nullable', 'array'],
            'items.*.subject_ids.*' => ['integer'],
        ]);
    }

    private function syncItems(ScmSubjectGroup $group, array $items): void
    {
        $group->items()->delete();
        foreach (array_values($items) as $i => $item) {
            $group->items()->create([
                'label' => $item['label'], 'patterns' => $item['patterns'], 'weight' => $item['weight'],
                'in_smct' => (bool) ($item['in_smct'] ?? false), 'sort' => $i,
                'slot_key' => $item['slot_key'] ?? null, 'subject_ids' => $item['subject_ids'] ?? null,
            ]);
        }
    }
}
