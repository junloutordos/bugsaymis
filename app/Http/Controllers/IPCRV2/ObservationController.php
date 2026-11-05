<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2Observation;
use App\Models\IPCRV2\IpcrV2Record;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A rater's notes about a ratee. Only the immediate supervisor (or OCD / Administrator) writes them; only the author
 * edits or removes their own. Private unless shared_with_ratee.
 */
class ObservationController extends Controller
{
    public function __construct(private IpcrV2WorkflowService $workflow) {}

    public function store(Request $request, int $id)
    {
        $record = IpcrV2Record::with(['coreItems:id,ipcr_v2_id', 'supportItems:id,ipcr_v2_id', 'user', 'period'])->findOrFail($id);
        $this->authorizeRater($request, $record);

        $data = $this->validated($request, $record);

        IpcrV2Observation::create($data + ['ipcr_v2_id' => $record->id, 'created_by' => $request->user()->id]);

        if ($data['shared_with_ratee'] && $record->user) {
            NotificationService::notifyUser(
                $record->user, 'IPCR Progress', $record->period?->label ?? "IPCR V2 #{$record->id}",
                'Your supervisor shared a note with you', route('my-accomplishments.index'), null,
            );
        }

        return back()->with('success', 'Note saved.');
    }

    public function update(Request $request, IpcrV2Observation $observation)
    {
        $record = $observation->record()->with(['coreItems:id,ipcr_v2_id', 'supportItems:id,ipcr_v2_id'])->firstOrFail();
        $this->authorizeRater($request, $record);
        abort_unless($observation->created_by === $request->user()->id, 403, 'You can only change your own notes.');

        $observation->update($this->validated($request, $record));

        return back()->with('success', 'Note updated.');
    }

    public function destroy(Request $request, IpcrV2Observation $observation)
    {
        $record = $observation->record()->firstOrFail();
        $this->authorizeRater($request, $record);
        abort_unless($observation->created_by === $request->user()->id, 403, 'You can only remove your own notes.');

        $observation->delete();

        return back()->with('success', 'Note removed.');
    }

    private function authorizeRater(Request $request, IpcrV2Record $record): void
    {
        abort_unless(
            $request->user()->isSuperAdmin() || $this->workflow->canManage($request->user(), $record),
            403,
            'Only the immediate supervisor can keep notes on this employee.'
        );
        $this->workflow->assertMutable($record);
    }

    private function validated(Request $request, IpcrV2Record $record): array
    {
        $data = $request->validate([
            'body'              => 'required|string|max:2000',
            'observed_on'       => 'required|date',
            'item_key'          => 'nullable|string|max:30',
            'shared_with_ratee' => 'boolean',
        ]);

        $out = [
            'body'                    => trim($data['body']),
            'observed_on'             => $data['observed_on'],
            'shared_with_ratee'       => (bool) ($data['shared_with_ratee'] ?? false),
            'ipcr_v2_core_item_id'    => null,
            'ipcr_v2_support_item_id' => null,
        ];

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
            $out[$kind === 'core' ? 'ipcr_v2_core_item_id' : 'ipcr_v2_support_item_id'] = (int) $itemId;
        }

        return $out;
    }
}
