<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class RewardController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        $rewards = Reward::with(['nomination.awardType', 'nomination.nominee', 'recorder'])
            ->orderByDesc('award_date')
            ->paginate(\App\Support\PerPage::resolve(20));

        return Inertia::render('Rewards/Awards/Index', ['rewards' => $rewards]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.manage');

        if ($praiseNomination->status !== PraiseNomination::STATUS_APPROVED) {
            return back()->withErrors(['nomination' => 'Only approved nominations can be awarded.']);
        }

        $data = $request->validate([
            'award_date' => 'required|date',
            'incentive_type' => 'required|in:cash,leave_credits,certificate,plaque,other',
            'incentive_value' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        DB::transaction(function () use ($data, $praiseNomination) {
            Reward::create([
                'nomination_id' => $praiseNomination->id,
                'award_date' => $data['award_date'],
                'incentive_type' => $data['incentive_type'],
                'incentive_value' => $data['incentive_value'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'recorded_by' => auth()->id(),
            ]);

            $praiseNomination->update(['status' => PraiseNomination::STATUS_AWARDED]);

            RecognitionLog::create([
                'nomination_id' => $praiseNomination->id,
                'actor_id' => auth()->id(),
                'action' => 'awarded',
                'notes' => "Incentive: {$data['incentive_type']}",
                'status_snapshot' => PraiseNomination::STATUS_AWARDED,
            ]);
        });

        return back()->with('success', 'Award recorded.');
    }

    public function update(Request $request, Reward $reward)
    {
        $this->authorize('rewards.manage');

        $data = $request->validate([
            'award_date' => 'required|date',
            'incentive_type' => 'required|in:cash,leave_credits,certificate,plaque,other',
            'incentive_value' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        $reward->update($data);

        return back()->with('success', 'Award updated.');
    }
}
