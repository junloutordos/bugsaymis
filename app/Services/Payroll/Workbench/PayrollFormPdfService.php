<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollComponent;
use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodSignature;
use App\Models\Payroll\PayrollSignatorySlot;
use App\Services\DigitalSignatureService;
use Carbon\Carbon;
use InvalidArgumentException;
use Mpdf\Mpdf;

/**
 * The COA payroll form. Two modes: `signed` (valid e-signatures + verification QR) and
 * `blank` (empty signature lines for wet ink — never shows a signature, even when signed).
 */
class PayrollFormPdfService
{
    public const MODES = ['signed', 'blank'];

    public function __construct(
        private PayrollSignatoryService $signatories,
        private DigitalSignatureService $sigService,
    ) {
    }

    public function render(PayrollPeriod $p, string $mode): string
    {
        $html = $this->html($p, $mode);

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'LEGAL-L', 'margin_top' => 7, 'margin_bottom' => 7, 'margin_left' => 6, 'margin_right' => 6,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle("Payroll {$p->payroll_no}");
        $mpdf->shrink_tables_to_fit = 1;
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    public function html(PayrollPeriod $p, string $mode): string
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Print mode must be signed or blank.');
        }

        $components = PayrollComponent::active()->get();
        $lines = $p->lines()->with('amounts')->orderBy('serial')->get();
        $sections = collect(['STAFF', 'FACULTY'])->map(fn ($s) => ['name' => $s, 'lines' => $lines->where('section', $s)->values()])->filter(fn ($s) => $s['lines']->isNotEmpty())->values();

        $totals = ['gross' => (float) $lines->sum('gross'), 'ded' => (float) $lines->sum('total_deductions'), 'net' => (float) $lines->sum('net'),
            'first' => (float) $lines->sum('first_half'), 'second' => (float) $lines->sum('second_half'), 'by' => []];
        foreach ($components as $c) {
            $totals['by'][$c->id] = (float) $lines->sum(fn ($l) => (float) ($l->amounts->firstWhere('component_id', $c->id)->amount ?? 0));
        }

        $from = Carbon::create($p->year, $p->month, 1);
        [$sigs, $qr, $verifyUrl] = $this->signatories($p, $mode);

        return view('payroll.workbench.form', [
            'period' => $p, 'sections' => $sections, 'components' => $components, 'totals' => $totals, 'mode' => $mode,
            'periodLabel' => mb_strtoupper($from->format('F')).' 1-'.$from->endOfMonth()->day.', '.$p->year,
            'words' => PayrollAmountInWords::pesos($totals['net']), 'sigs' => $sigs, 'qr' => $qr, 'verifyUrl' => $verifyUrl,
            'entity' => 'PHILIPPINE SCIENCE HIGH SCHOOL CARAGA REGION CAMPUS',
        ])->render();
    }

    /** @return array{0: array<string,array>, 1: ?string, 2: ?string} slot code => print data, QR base64 svg, verification url */
    private function signatories(PayrollPeriod $p, string $mode): array
    {
        $rows = $p->signatures()->whereNull('voided_at')->with(['user', 'digitalSignature'])->get()->keyBy('slot_code');
        $live = collect($this->signatories->snapshotFor(now()))->keyBy('code');
        $slots = PayrollSignatorySlot::where('is_active', true)->orderBy('sign_order')->orderBy('id')->get();

        $out = [];
        $token = null;
        foreach ($slots as $slot) {
            /** @var PayrollPeriodSignature|null $row */
            $row = $rows->get($slot->code);
            $name = $row?->name_snapshot ?? ($live[$slot->code]['name'] ?? null);
            $valid = $row && $row->isValid() && $mode === 'signed';
            $image = null;
            if ($valid && $row->user) {
                $image = $this->sigService->getSignatureDataUri($row->user);
                $token ??= $row->digitalSignature?->verification_token;
            }
            $out[$slot->code] = [
                'box' => $slot->box, 'label' => $slot->label,
                'name' => $name ? mb_strtoupper($name) : '', 'designation' => $row?->designation_snapshot ?? $slot->designation,
                'signed' => $valid, 'signed_at' => $valid ? $row->signed_at->format('F j, Y g:i A') : null, 'image' => $image,
            ];
        }

        $qr = $token ? base64_encode($this->sigService->generateQrSvg($token, 90)) : null;

        return [$out, $qr, $token ? route('document.verify', $token) : null];
    }
}
