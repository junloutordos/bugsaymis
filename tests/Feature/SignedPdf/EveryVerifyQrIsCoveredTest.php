<?php

namespace Tests\Feature\SignedPdf;

use Tests\TestCase;

/**
 * Guard: a file that prints a verification QR must also fingerprint the PDF it produces, otherwise the "Check a PDF
 * file" box on its verification page can never recognise an official copy. A new PDF with a QR fails here until it
 * calls SignedPdfRegistry (or is listed below with the reason it makes no PDF).
 */
class EveryVerifyQrIsCoveredTest extends TestCase
{
    private const QR_BUILDERS = ["route('document.verify", "signedRoute('document.verify", "route('itjr.verify", "route('issuances.verify", "route('coa.verify", "generateQrSvg("];

    /** file => why it needs no registration */
    private const NOT_A_SERVER_PDF = [
        'app/Http/Controllers/MessengerialController.php' => 'browser-printed HTML page, no server PDF',
        'app/Http/Controllers/HR/LeaveApplicationController.php' => 'browser-printed Inertia page, no server PDF',
        'app/Http/Controllers/DocumentVerificationController.php' => 'the verification pages themselves',
        'app/Http/Controllers/PDSController.php' => 'only passes the verify URL to the page; the PDF is built by PdsPdfService',
        'app/Http/Controllers/UserController.php' => 'employee ID card, not a signed document',
        'app/Http/Controllers/EmployeeIdController.php' => 'employee ID card, not a signed document',
        'app/Http/Controllers/IssuanceController.php' => 'screen QR only; the PDF is made by IssuanceService',
        'app/Mail/CoaIssuedMail.php' => 'email link only',
        'app/Mail/IssuanceReleasedMail.php' => 'email link only',
        'app/Services/Signature/SignatureActivityService.php' => 'activity list, no PDF of a signed document',
        'app/Services/DigitalSignatureService.php' => 'the shared builders; they tag the request themselves',
        'app/Services/Signature/SignedPdfRegistry.php' => 'the registry',
        'app/Services/Payroll/Workbench/PayrollFormPdfService.php' => 'delivered over HTTP only; its QR comes from generateQrSvg(token), which tags the request, and CaptureSignedPdfs fingerprints the response',
        'app/Services/IHeat/IHeatSigningService.php' => 'delivered over HTTP only; its footer comes from documentFooter(), which tags the request, and CaptureSignedPdfs fingerprints the response',
    ];

    public function test_every_file_that_builds_a_verification_qr_fingerprints_its_pdf(): void
    {
        $missing = [];
        foreach ($this->phpFiles(base_path('app')) as $file) {
            $rel = str_replace(base_path().'/', '', $file);
            if (isset(self::NOT_A_SERVER_PDF[$rel])) {
                continue;
            }
            $src = file_get_contents($file);
            $builds = array_filter(self::QR_BUILDERS, fn ($needle) => str_contains($src, $needle));
            if ($builds && ! str_contains($src, 'SignedPdfRegistry')) {
                $missing[] = $rel;
            }
        }

        $this->assertSame([], $missing, "These files build a verification QR but never reach SignedPdfRegistry:\n".implode("\n", $missing));
    }

    private function phpFiles(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() === 'php') {
                $out[] = $f->getPathname();
            }
        }

        return $out;
    }
}
