<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmSignatory;
use App\Models\SCM\ScmStandingRule;
use App\Models\SCM\ScmSubjectGroup;
use App\Services\SCM\ScmRules;
use App\Services\SCM\ScmSignatoryResolver;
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
            'groups' => ScmSubjectGroup::with('items')->where('school_year_id', $sy->id)
                ->orderBy('level_id')->orderBy('strand')->get(),
            'strands' => Section::whereNotNull('strand')->where('strand', '!=', '')->distinct()->orderBy('strand')->pluck('strand'),
            'rules' => ScmRules::forSchoolYear($sy->id)->all(),
            'signatories' => ScmSignatory::orderBy('sort')->get(['id', 'role_key', 'display_name', 'title', 'mode'])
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

    public function updateRules(Request $request)
    {
        $keys = array_keys(ScmRules::DEFAULTS);
        $data = $request->validate(['school_year_id' => ['required', 'integer', 'exists:school_years,id']]
            + array_fill_keys($keys, ['required', 'numeric', 'min:0', 'max:100']));

        foreach ($keys as $key) {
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
        ]);

        DB::transaction(function () use ($data) {
            ScmSignatory::query()->delete();
            foreach (array_values($data['signatories']) as $i => $row) {
                ScmSignatory::create($row + ['sort' => $i]);
            }
        });

        return back()->with('success', 'Signatories saved.');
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
            'items.*.patterns' => ['required', 'string', 'max:255'],
            'items.*.weight' => ['required', 'numeric', 'gt:0', 'max:99'],
            'items.*.in_smct' => ['boolean'],
        ]);
    }

    private function syncItems(ScmSubjectGroup $group, array $items): void
    {
        $group->items()->delete();
        foreach (array_values($items) as $i => $item) {
            $group->items()->create([
                'label' => $item['label'], 'patterns' => $item['patterns'], 'weight' => $item['weight'],
                'in_smct' => (bool) ($item['in_smct'] ?? false), 'sort' => $i,
            ]);
        }
    }
}
