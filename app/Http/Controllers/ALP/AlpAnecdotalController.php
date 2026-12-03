<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpAnecdotalReport;
use App\Models\ALP\AlpProgramCycle;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpAnecdotalService;
use App\Services\ALP\AlpCertificateService;
use App\Services\ALP\AlpPdfService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AlpAnecdotalController extends Controller
{
    public function __construct(private readonly AlpAnecdotalService $reports) {}

    public function store(Request $request, AlpProgramCycle $cycle)
    {
        $data = $request->validate([
            'id' => 'nullable|integer', 'alp_membership_id' => 'required|integer',
            'quarter' => ['required', Rule::in(AlpAnecdotalService::QUARTERS)],
            'narrative' => 'required|string|max:4000', 'send' => 'required|boolean', 'pin' => 'nullable|string',
        ]);
        $this->reports->save($cycle, $request->user(), $data, (bool) $data['send'], $data['pin'] ?? null);

        return back()->with('success', $data['send'] ? 'Signed and sent to the parent/guardian.' : 'Draft saved.');
    }

    public function resend(Request $request, AlpProgramCycle $cycle, AlpAnecdotalReport $report)
    {
        abort_unless($report->alp_program_cycle_id === $cycle->id, 404);
        $this->reports->resend($report, $request->user());

        return back()->with('success', 'The parent/guardian was emailed a new link.');
    }

    public function withdraw(Request $request, AlpProgramCycle $cycle, AlpAnecdotalReport $report)
    {
        abort_unless($report->alp_program_cycle_id === $cycle->id, 404);
        $this->reports->withdraw($report, $request->user());

        return back()->with('success', 'Withdrawn. The parent link no longer works.');
    }

    public function pdf(Request $request, AlpAnecdotalReport $report, AlpAccessService $access, AlpCertificateService $certificates, AlpPdfService $pdf)
    {
        $user = $request->user();
        abort_unless($access->canManage($user, $report->cycle) || (int) $report->cycle->coordinator_id === (int) $user->id || (int) $certificates->cidChief()?->id === (int) $user->id, 403);

        return response($pdf->plain($this->reports->html($report)), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="anecdotal-report-'.$report->id.'.pdf"']);
    }
}
