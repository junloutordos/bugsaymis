<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\RecordRequest;
use Mpdf\Mpdf;

/** The printed request slip and claim stub, form PSHS-00-F-REG-12-Ver02-Rev3. */
class RequestSlipPdf
{
    public function html(RecordRequest $request): string
    {
        return view('pdf.request-center.slip', ['record' => $request->load('items.steps')])->render();
    }

    public function render(RecordRequest $request): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => sys_get_temp_dir(),
            'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 12, 'margin_bottom' => 10,
        ]);
        $mpdf->SetTitle("Request slip {$request->number}");
        $mpdf->WriteHTML($this->html($request));

        return $mpdf->Output('', 'S');
    }

    public function response(RecordRequest $request)
    {
        return response($this->render($request), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$request->number}.pdf\"",
        ]);
    }
}
