<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAppeal;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseAppealController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $appeals = PraiseAppeal::where('status', 'pending')
            ->with(['nomination.awardType', 'nomination.nominee', 'filedBy'])
            ->orderBy('filed_at')
            ->get();

        return Inertia::render('Rewards/Appeals/Index', ['appeals' => $appeals]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $user = $request->user();
        abort_unless($praiseNomination->nominee_id === $user->id || $praiseNomination->nominated_by === $user->id, 403);

        $data = $request->validate([
            'scope' => 'required|in:campus,system',
            'reason' => 'required|string|max:2000',
        ]);

        $this->workflow->fileAppeal($praiseNomination, $data['scope'], $data['reason'], $user);

        return back()->with('success', 'Appeal filed.');
    }

    public function decide(Request $request, PraiseAppeal $praiseAppeal)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:denied,granted',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decideAppeal($praiseAppeal, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Appeal decision recorded.');
    }
}
