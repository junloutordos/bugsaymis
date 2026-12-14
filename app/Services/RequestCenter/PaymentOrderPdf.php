<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\PaymentOrder;
use Mpdf\Mpdf;

class PaymentOrderPdf
{
    public function response(PaymentOrder $order)
    {
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A5', 'tempDir' => sys_get_temp_dir()]);
        $mpdf->SetTitle("Order of payment {$order->number}");
        $mpdf->WriteHTML(view('pdf.request-center.order', ['order' => $order->load('request', 'issuer')])->render());

        return response($mpdf->Output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$order->number}.pdf\"",
        ]);
    }
}
