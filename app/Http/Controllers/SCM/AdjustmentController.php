<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmOverrideService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdjustmentController extends Controller
{
    public function __construct(private ScmAccess $access, private ScmOverrideService $overrides)
    {
    }

    public function attendance(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:600'],
            'changes.*.student_id' => ['required', 'integer'],
            'changes.*.month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'changes.*.category' => ['required', Rule::in(ScmOverrideService::CATEGORIES)],
            'changes.*.value' => ['present', 'nullable', 'integer', 'between:0,31'],
        ]);

        $this->overrides->saveAttendance($packet, $data['changes'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function storeCase(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $case = $this->overrides->saveCase($packet, $this->caseData($request), $request->user()->id);

        return response()->json(['ok' => true, 'case' => ['id' => $case->id]]);
    }

    public function updateCase(Request $request, ScmPacket $packet, ScmManualCase $manualCase)
    {
        $this->guard($request, $packet);
        $case = $this->overrides->saveCase($packet, $this->caseData($request), $request->user()->id, $manualCase);

        return response()->json(['ok' => true, 'case' => ['id' => $case->id]]);
    }

    public function destroyCase(Request $request, ScmPacket $packet, ScmManualCase $manualCase)
    {
        $this->guard($request, $packet);
        $this->overrides->deleteCase($packet, $manualCase, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function profile(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:200'],
            'changes.*.student_id' => ['required', 'integer'],
            'changes.*.value' => ['present', 'nullable', Rule::in(ScmOverrideService::SCHOLAR_VALUES)],
        ]);

        $this->overrides->saveScholar($packet, $data['changes'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function reasons(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'kind' => ['required', Rule::in(ScmOverrideService::REASON_KINDS)],
            'rows' => ['present', 'array', 'max:30'],
            'rows.*.reason' => ['required', 'string', 'max:255'],
            'rows.*.count' => ['required', 'integer', 'between:1,999'],
            'justification' => ['nullable', 'string', 'max:500'],
        ]);

        $this->overrides->saveReasons($packet, $data['kind'], $data['rows'], $data['justification'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    private function guard(Request $request, ScmPacket $packet): void
    {
        abort_unless($this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be adjusted.');
    }

    private function caseData(Request $request): array
    {
        return $request->validate([
            'student_id' => ['required', 'integer'],
            'incident_date' => ['required', 'date'],
            'offense' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(ScmManualCase::STATUSES)],
            'action_taken' => ['nullable', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
    }
}
