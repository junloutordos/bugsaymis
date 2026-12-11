<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpAward;
use App\Models\ALP\AlpProgramCycle;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** SWR-2026-0085: a club's awards. No approval step, and open in every cycle status since awards often come late. */
class AlpAwardController extends Controller
{
    public function __construct(private AlpAccessService $access, private AlpWorkflowService $workflow) {}

    public function store(Request $request, AlpProgramCycle $cycle)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        $award = $cycle->awards()->create($this->validated($request) + ['created_by' => $request->user()->id]);
        $this->workflow->log($cycle, $request->user(), 'award_created', $award, ['title' => $award->title]);

        return back()->with('success', 'Award recorded.');
    }

    public function update(Request $request, AlpProgramCycle $cycle, AlpAward $award)
    {
        $this->authorizeAward($request, $cycle, $award);
        $award->update($this->validated($request));
        $this->workflow->log($cycle, $request->user(), 'award_updated', $award, ['title' => $award->title]);

        return back()->with('success', 'Award updated.');
    }

    public function destroy(Request $request, AlpProgramCycle $cycle, AlpAward $award)
    {
        $this->authorizeAward($request, $cycle, $award);
        $award->delete();
        $this->workflow->log($cycle, $request->user(), 'award_deleted', $award, ['title' => $award->title]);

        return back()->with('success', 'Award deleted.');
    }

    private function authorizeAward(Request $request, AlpProgramCycle $cycle, AlpAward $award): void
    {
        abort_unless((int) $award->alp_program_cycle_id === (int) $cycle->id, 404);
        $this->access->authorizeManage($request->user(), $cycle);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'date_received' => 'required|date|before_or_equal:today',
            'classification' => ['required', Rule::in(AlpAward::CLASSIFICATIONS)],
            'classification_other' => 'nullable|required_if:classification,Other|string|max:100',
            'placement' => ['required', Rule::in(AlpAward::PLACEMENTS)],
            'level' => ['required', Rule::in(AlpAward::LEVELS)],
            'recipient' => 'required|string|max:255',
            'field' => ['required', Rule::in(AlpAward::FIELDS)],
            'field_other' => 'nullable|required_if:field,Other|string|max:100',
            'awarding_body' => 'required|string|max:255',
        ]);
        $data['classification_other'] = $data['classification'] === 'Other' ? $data['classification_other'] : null;
        $data['field_other'] = $data['field'] === 'Other' ? $data['field_other'] : null;

        return $data;
    }
}
