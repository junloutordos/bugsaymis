<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2CoachingSession;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class IpcrV2CoachingSessionController extends Controller
{
    public function __construct(private IpcrV2WorkflowService $workflow) {}

    public function store(Request $request, int $ipcrV2)
    {
        $record = IpcrV2Record::with(['coreItems:id,ipcr_v2_id', 'supportItems:id,ipcr_v2_id'])->findOrFail($ipcrV2);
        $this->authorizeRater($request, $record);

        $data = $request->validate([
            'item_key' => 'nullable|string|max:30',
            'activity_type' => 'required|in:monitoring,coaching',
            'mechanism' => 'required|in:one_on_one,group',
            'meeting_date' => 'required|date',
            'channel_memo' => 'boolean',
            'channel_others' => 'nullable|string|max:255',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $itemColumns = ['ipcr_v2_core_item_id' => null, 'ipcr_v2_support_item_id' => null];
        if (! empty($data['item_key'])) {
            [$kind, $itemId] = array_pad(explode(':', $data['item_key'], 2), 2, null);
            $owned = match ($kind) {
                'core'    => $record->coreItems->contains('id', (int) $itemId),
                'support' => $record->supportItems->contains('id', (int) $itemId),
                default   => false,
            };
            if (! $owned) {
                throw ValidationException::withMessages(['item_key' => 'Pick one of this IPCR\'s targets.']);
            }
            $itemColumns[$kind === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id'] = (int) $itemId;
        }
        unset($data['item_key']);

        $record->coachingSessions()->create(array_merge($data, $itemColumns, [
            'conducted_by_name' => $request->user()->name,
            'conducted_at' => now(),
        ]));

        return back()->with('success', 'Coaching session logged.');
    }

    public function destroy(Request $request, int $ipcrV2, IpcrV2CoachingSession $coachingSession)
    {
        $record = IpcrV2Record::findOrFail($ipcrV2);
        $this->authorizeRater($request, $record);
        abort_if($coachingSession->ipcr_v2_id !== $record->id, 404);

        $coachingSession->delete();

        return back()->with('success', 'Coaching session removed.');
    }

    /** Immediate supervisor / OCD (existing rule) and, like everywhere else, the Administrator. */
    private function authorizeRater(Request $request, IpcrV2Record $record): void
    {
        if (! $request->user()->isSuperAdmin()) {
            $this->workflow->assertCanManage($request->user(), $record);
        }
    }
}
