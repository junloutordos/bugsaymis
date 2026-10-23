<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\IlaComplianceSummaryService;
use App\Services\ClassRecord\IlaComplianceSummaryPdfService;
use App\Services\DigitalSignatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** Summary of ILA Compliance (SWR-2026-0026) — the ACIDAA's per-section, per-quarter page. */
class IlaComplianceSummaryController extends Controller
{
    public function __construct(
        private readonly IlaComplianceSummaryService $summaries,
        private readonly IlaComplianceSummaryPdfService $pdf,
        private readonly DigitalSignatureService $signatures,
    ) {}

    private function schoolYear(): SchoolYear
    {
        return SchoolYear::where('is_current', true)->firstOrFail();
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $sy = $this->schoolYear();
        abort_unless($this->summaries->canView($user, $sy->id), 403);

        $sections = $this->summaries->sections($sy->id);
        $sectionId = (int) $request->query('section', $sections->first()?->id ?? 0);
        abort_unless(! $sectionId || $sections->pluck('id')->contains($sectionId), 403, 'That section has no ILP subjects.');
        $quarter = (int) $request->query('quarter', 1);
        abort_unless(in_array($quarter, [1, 2, 3, 4], true), 422);

        $summary = $sectionId ? $this->summaries->find($sy->id, $sectionId, $quarter) : null;

        return Inertia::render('ClassRecord/Ila/Summary', [
            'schoolYear' => $sy->name,
            'sections' => $sections->map(fn ($s) => ['id' => $s->id, 'label' => "Grade {$s->levelid} {$s->sectionname}"])->values(),
            'sectionId' => $sectionId ?: null,
            'quarter' => $quarter,
            'data' => $sectionId ? $this->summaries->dataFor($sy->id, $sectionId, $quarter, $summary) : null,
            'workflow' => [
                'status' => $summary?->status ?? IlaComplianceSummary::STATUS_DRAFT,
                'status_label' => IlaComplianceSummaryService::statusLabel($summary?->status),
                'can_submit' => $this->summaries->canPrepare($user, $sy->id)
                    && ($summary === null || $summary->status === IlaComplianceSummary::STATUS_DRAFT),
                'returned' => $summary?->returned_reason && $summary->status === IlaComplianceSummary::STATUS_DRAFT ? [
                    'by' => $summary->returnedBy?->name, 'at' => $summary->returned_at?->toISOString(), 'reason' => $summary->returned_reason,
                ] : null,
                'has_pin' => ! empty($user->signature_pin),
                'signature_uri' => $this->signatures->getSignatureDataUri($user),
                'pdf_url' => $sectionId ? route('class-records.ila-summary.pdf', ['section' => $sectionId, 'quarter' => $quarter]) : null,
            ],
        ]);
    }

    public function submit(Request $request)
    {
        $data = $request->validate([
            'section_id' => 'required|integer',
            'quarter' => 'required|integer|between:1,4',
            'pin' => 'nullable|string|max:20',
        ]);

        $this->summaries->submit($this->schoolYear()->id, (int) $data['section_id'], (int) $data['quarter'], Auth::user(), $data['pin'] ?? null);

        return back()->with('success', 'Summary signed and sent to the CID Chief.');
    }

    public function pdf(Request $request)
    {
        $user = Auth::user();
        $sy = $this->schoolYear();
        abort_unless($this->summaries->canView($user, $sy->id), 403);
        $sectionId = (int) $request->query('section');
        $quarter = (int) $request->query('quarter', 1);
        abort_unless($sectionId && in_array($quarter, [1, 2, 3, 4], true), 422);

        return $this->pdf->stream($sy, $sectionId, $quarter);
    }
}
