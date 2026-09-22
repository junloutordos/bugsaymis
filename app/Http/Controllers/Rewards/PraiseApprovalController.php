<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseApprovalController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $nominations = PraiseNomination::with(['awardType', 'nominee', 'nominator'])
            ->where('status', PraiseNomination::STATUS_EVALUATED)
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Rewards/Approvals/Index', ['nominations' => $nominations]);
    }

    public function decide(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decide($praiseNomination, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Decision recorded.');
    }
}
