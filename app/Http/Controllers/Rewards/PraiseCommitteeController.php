<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseCommitteeMember;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseCommitteeController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        return Inertia::render('Rewards/Committee/Index', [
            'members' => PraiseCommitteeMember::with('user:id,name,email')
                ->orderBy('level')
                ->orderByDesc('is_chairperson')
                ->orderBy('seat')
                ->get(),
            'employees' => User::employees()->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.committee.manage');

        PraiseCommitteeMember::create($this->validated($request));

        return back()->with('success', 'Committee member added.');
    }

    public function update(Request $request, PraiseCommitteeMember $praiseCommitteeMember)
    {
        $this->authorize('rewards.committee.manage');

        $praiseCommitteeMember->update($this->validated($request));

        return back()->with('success', 'Committee member updated.');
    }

    public function destroy(PraiseCommitteeMember $praiseCommitteeMember)
    {
        $this->authorize('rewards.committee.manage');

        $praiseCommitteeMember->delete();

        return back()->with('success', 'Committee member removed.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'user_id' => 'required|exists:users,id',
            'level' => 'required|in:campus,system',
            'seat' => 'required|string|max:255',
            'award_type_id' => 'nullable|exists:praise_award_types,id',
            'specialist_role' => 'nullable|string|max:100',
            'is_chairperson' => 'boolean',
            'is_secretariat' => 'boolean',
            'active_from' => 'required|date',
            'active_until' => 'nullable|date|after_or_equal:active_from',
        ]);
    }
}
