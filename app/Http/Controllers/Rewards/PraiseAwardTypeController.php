<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PraiseAwardTypeController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        return Inertia::render('Rewards/RewardTypes/Index', [
            'awardTypes' => PraiseAwardType::with('criteria')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.manage');

        $data = $this->validated($request);
        $criteria = $data['criteria'];
        unset($data['criteria']);

        $data['created_by'] = auth()->id();

        DB::transaction(function () use ($data, $criteria) {
            $type = PraiseAwardType::create($data);
            $this->syncCriteria($type, $criteria);
        });

        return redirect()->route('rewards.types.index')->with('success', 'Award type created.');
    }

    public function update(Request $request, PraiseAwardType $praiseAwardType)
    {
        $this->authorize('rewards.manage');

        $data = $this->validated($request, $praiseAwardType);
        $criteria = $data['criteria'];
        unset($data['criteria']);

        DB::transaction(function () use ($praiseAwardType, $data, $criteria) {
            $praiseAwardType->update($data);
            $this->syncCriteria($praiseAwardType, $criteria);
        });

        return back()->with('success', 'Award type updated.');
    }

    public function destroy(PraiseAwardType $praiseAwardType)
    {
        $this->authorize('rewards.manage');

        $praiseAwardType->delete();

        return back()->with('success', 'Award type deleted.');
    }

    private function validated(Request $request, ?PraiseAwardType $ignoring = null): array
    {
        $data = $request->validate([
            'code' => 'required|string|max:100|unique:praise_award_types,code' . ($ignoring ? ",{$ignoring->id}" : ''),
            'name' => 'required|string|max:255',
            'official_form_no' => 'nullable|string|max:255',
            'level' => 'nullable|in:campus,system',
            'category' => 'nullable|in:individual,team',
            'scoring_mode' => 'required|in:scored,eligibility_only,classification',
            'min_years_employed' => 'nullable|integer|min:0',
            'min_vs_rating_periods' => 'nullable|integer|min:0',
            'requires_clearance' => 'boolean',
            'min_evaluators' => 'nullable|integer|min:0',
            'rater_composition' => 'nullable|array',
            'classification_rule' => 'nullable|array',
            'campus_cash_prize_max' => 'nullable|numeric|min:0',
            'campus_incentive_note' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'criteria' => 'array',
            'criteria.*.label' => 'required_with:criteria|string|max:255',
            'criteria.*.description' => 'nullable|string',
            'criteria.*.weight' => 'required_with:criteria|numeric|min:0|max:100',
            'criteria.*.sub_criteria' => 'nullable|array',
        ]);

        if ($data['scoring_mode'] === 'scored') {
            $sum = round(collect($data['criteria'] ?? [])->sum('weight'), 2);
            if ($sum !== 100.0) {
                throw ValidationException::withMessages(['criteria' => "Criteria weights must sum to 100 (currently {$sum})."]);
            }
        }

        return $data;
    }

    private function syncCriteria(PraiseAwardType $type, array $criteria): void
    {
        $type->criteria()->delete();

        foreach ($criteria as $index => $criterion) {
            PraiseAwardCriterion::create([
                'award_type_id' => $type->id,
                'label' => $criterion['label'],
                'description' => $criterion['description'] ?? null,
                'weight' => $criterion['weight'],
                'sort_order' => $index + 1,
                'sub_criteria' => $criterion['sub_criteria'] ?? null,
            ]);
        }
    }
}
