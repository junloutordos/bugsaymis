<?php

namespace App\Mail;

use App\Models\Administration\CoaVisit;
use App\Services\CertificateOfAppearanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/** Copy of every issued certificate for the employee who requested them. */
class CoaRequesterIssuedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public CoaVisit $visit) {}

    public function build(): static
    {
        $visit = $this->visit->loadMissing(['certificates', 'requester']);

        $mail = $this
            ->subject('Your Certificate of Appearance request was approved — PSHS-CRC')
            ->view('emails.coa_requester_issued')
            ->with(['visit' => $visit]);

        $svc = app(CertificateOfAppearanceService::class);
        foreach ($visit->certificates as $cert) {
            try {
                $mail->attachData(
                    Storage::disk('s3')->get($svc->pdfPath($cert)),
                    $cert->control_number . '.pdf',
                    ['mime' => 'application/pdf'],
                );
            } catch (\Throwable) {
                // PDF unavailable — the email still lists the control numbers
            }
        }

        return $mail;
    }
}
