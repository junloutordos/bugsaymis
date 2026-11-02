<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Services\HR\DtrMonthlySummaryPdfService;
use Illuminate\Http\Request;

class DtrMonthlySummaryController extends Controller
{
    public function __construct(private DtrMonthlySummaryPdfService $pdf)
    {
    }

    public function show(Request $request)
    {
        $this->authorize('hr.dtr.view');

        $data = $request->validate([
            'year'  => 'required|integer|min:2020|max:2099',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $months   = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $filename = "dtr-summary-{$data['year']}-{$months[$data['month']]}.pdf";

        return response($this->pdf->render((int) $data['year'], (int) $data['month']), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
