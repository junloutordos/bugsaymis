<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpCertificate;
use App\Models\ALP\AlpProgramCycle;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpCertificateService;
use Illuminate\Http\Request;

class AlpCertificateController extends Controller
{
    public function __construct(private readonly AlpCertificateService $certificates) {}

    public function sign(Request $request, AlpProgramCycle $cycle)
    {
        $data = $request->validate(['pin' => 'nullable|string']);
        $count = $this->certificates->sign($cycle, $request->user(), $data['pin'] ?? null);

        return back()->with('success', "{$count} certificate(s) signed.");
    }

    public function preview(Request $request, AlpProgramCycle $cycle, AlpAccessService $access)
    {
        $user = $request->user();
        abort_unless($access->canManage($user, $cycle) || (int) $cycle->coordinator_id === (int) $user->id || (int) $this->certificates->cidChief()?->id === (int) $user->id, 403);
        $certificate = AlpCertificate::where('alp_program_cycle_id', $cycle->id)->orderBy('certificate_no')->firstOrFail();

        return response($this->certificates->pdf($certificate), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="certificate-preview.pdf"']);
    }
}
