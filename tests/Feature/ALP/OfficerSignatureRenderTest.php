<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\Student;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class OfficerSignatureRenderTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private const IMG = 'data:image/png;base64,';

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function officer(AlpProgramCycle $cycle, string $last, string $position, bool $president = false): Student
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $m = $this->alpMember($cycle, $student);
        AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $position, 'is_president' => $president, 'sort_order' => $president ? 0 : 1]);

        return $student;
    }

    private function doc(AlpProgramCycle $cycle, string $type): AlpDocument
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', $type)->firstOrFail();
    }

    private function report(AlpProgramCycle $cycle): AlpReport
    {
        return AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'financial', 'period' => 'Q1',
            'form_code' => 'PSHS-00-F-DSA-34', 'version_no' => 2, 'revision_no' => 0, 'data' => ['total_income' => 500], 'status' => 'draft',
        ]);
    }

    private function html(AlpDocument|AlpReport $form): string
    {
        $pdf = app(AlpPdfService::class);

        return $form instanceof AlpDocument ? $pdf->documentHtml($form->fresh()) : $pdf->reportHtml($form->fresh());
    }

    public static function presidentForms(): array
    {
        return [['application'], ['constitution'], ['adviser_acceptance'], ['calendar']];
    }

    #[DataProvider('presidentForms')]
    public function test_the_president_signature_prints_on_the_form_after_signing(string $type): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, $type);

        $baseline = substr_count($this->html($doc), self::IMG); // some forms already embed a letterhead image

        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        $html = $this->html($doc);

        $this->assertSame($baseline + 1, substr_count($html, self::IMG));
        $this->assertStringContainsString('Digitally signed', $html);
        // the officer's verification is the cover/cycle QR now, never a per-form QR above the signature
        $this->assertStringNotContainsString('E-signed by the ALP officer', $html);
        $this->assertStringContainsString('Digitally Signed Document', $html);
    }

    public function test_the_financial_report_prints_the_treasurer_and_president_cells_independently(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $treas = $this->officer($cycle, 'Money', 'Treasurer');
        $report = $this->report($cycle);
        $svc = app(OfficerFormSigningService::class);

        $baseline = substr_count($this->html($report), self::IMG);

        $svc->sign($treas, $report, 'treasurer', '123456');
        $this->assertSame($baseline + 1, substr_count($this->html($report), self::IMG));

        $svc->sign($pres, $report, 'president', '123456');
        $this->assertSame($baseline + 2, substr_count($this->html($report), self::IMG));
    }

    public function test_a_stale_signature_prints_no_image_but_the_typed_name_stays(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        $baseline = substr_count($this->html($doc), self::IMG);
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');

        $doc->content = ['a2_active_members' => 'Changed after signing'];
        $doc->save();
        $html = $this->html($doc);

        $this->assertSame($baseline, substr_count($html, self::IMG));
        $this->assertStringNotContainsString('E-signed by the ALP officer', $html);
        $this->assertStringContainsStringIgnoringCase('prez', $html);
    }

    public function test_forms_without_an_officer_slot_are_unchanged(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        app(OfficerFormSigningService::class)->sign($pres, $this->doc($cycle, 'application'), 'president', '123456');

        foreach (['officers', 'risk_plan', 'class_list'] as $type) {
            $html = $this->html($this->doc($cycle, $type));
            $this->assertStringNotContainsString('E-signed by the ALP officer', $html, $type);
            $this->assertStringNotContainsString('Digitally signed', $html, $type);
        }
    }

    public function test_rendering_runs_one_student_signature_query_and_a_real_pdf_is_produced(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'calendar');
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');

        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'signer_type')) {
                $queries++;
            }
        });
        $this->html($doc);
        $this->assertSame(1, $queries);

        $this->assertStringStartsWith('%PDF', app(AlpPdfService::class)->document($doc->fresh()));
        $this->assertStringStartsWith('%PDF', app(AlpPdfService::class)->report($this->report($cycle)));
    }
}
