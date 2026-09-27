<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseSystemForwardController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $forwards = PraiseSystemForward::whereIn('status', ['submitted', 'deferred'])
            ->with(['nomination.awardType', 'nomination.nominee', 'forwardedBy'])
            ->orderBy('forwarded_at')
            ->get();

        return Inertia::render('Rewards/SystemForwards/Index', ['forwards' => $forwards]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.approve');

        $this->workflow->forwardToSystem($praiseNomination, $request->user());

        return back()->with('success', 'Nomination forwarded to the System-level committee.');
    }

    public function decide(Request $request, PraiseSystemForward $praiseSystemForward)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected,deferred',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decideSystemForward($praiseSystemForward, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Decision recorded.');
    }
}
