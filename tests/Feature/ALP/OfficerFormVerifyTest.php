<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class OfficerFormVerifyTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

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

    private function signedUrl(string $type, int $id): string
    {
        return URL::signedRoute('document.verify.doc', ['type' => $type, 'id' => $id]);
    }

    public function test_a_signed_form_lists_the_officer_with_a_valid_signature_and_no_image(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');

        $res = $this->get($this->signedUrl('alp-document', $doc->id))->assertOk();
        $entries = $res->viewData('entries');

        $this->assertCount(1, $entries);
        $this->assertSame('ALP President', $entries[0]['stage']);
        $this->assertStringContainsStringIgnoringCase('prez', $entries[0]['signer']);
        $this->assertTrue($entries[0]['valid']);
        $this->assertNull($entries[0]['signature_uri']);
        $this->assertNull($entries[0]['badge_id']);
    }

    public function test_the_financial_report_is_signed_treasurer_first(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $treasurer = $this->officer($cycle, 'Purse', 'Treasurer');
        $report = $this->report($cycle);
        $service = app(OfficerFormSigningService::class);

        try {
            $service->sign($pres, $report, 'president', '123456');
            $this->fail('The President signed before the Treasurer.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Treasurer signs', $e->getMessage());
        }
        $service->sign($treasurer, $report, 'treasurer', '123456');
        $this->assertNotNull($service->sign($pres, $report, 'president', '123456'));
    }

    public function test_a_tampered_signature_row_is_invalid(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        $sig = app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        DigitalSignature::whereKey($sig->id)->update(['document_hash' => str_repeat('b', 64)]);

        $entries = $this->get($this->signedUrl('alp-document', $doc->id))->assertOk()->viewData('entries');

        $this->assertFalse($entries[0]['valid']);
    }

    public function test_content_changed_since_signing_is_flagged_not_valid(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        $doc->content = ['a2_active_members' => 'Edited later'];
        $doc->save();

        $entries = $this->get($this->signedUrl('alp-document', $doc->id))->assertOk()->viewData('entries');

        $this->assertFalse($entries[0]['valid']);
        $this->assertStringContainsString('Content changed since signing', $entries[0]['position']);
    }

    public function test_a_same_numbered_employee_is_never_named_for_a_student_signature(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $report = $this->report($cycle);
        $sig = app(OfficerFormSigningService::class)->sign($pres, $report, 'president', '123456');
        $employee = User::factory()->create(['id' => $pres->id, 'name' => 'Employee Lookalike']);
        DigitalSignature::create([
            'signable_type' => AlpReport::class, 'signable_id' => $report->id, 'signer_id' => $employee->id,
            'document_hash' => str_repeat('a', 64), 'signature' => 'x', 'signature_type' => 'hmac',
            'verification_token' => (string) Str::uuid(), 'document_title' => 'employee approval',
            'metadata' => ['stage' => 'adviser'], 'signed_at' => now()->subDay(),
        ]);

        $entries = collect($this->get($this->signedUrl('alp-report', $report->id))->assertOk()->viewData('entries'));
        $student = $entries->firstWhere('stage', 'ALP President');

        $this->assertNotNull($student);
        $this->assertStringContainsStringIgnoringCase('prez', $student['signer']);
        $this->assertStringNotContainsString('Employee Lookalike', $student['signer']);
        $this->assertSame('Employee Lookalike', $entries->firstWhere('stage', 'Adviser')['signer']);

        // the generic token page must not name the employee for the student's token either
        $res = $this->get(route('document.verify', $sig->verification_token));
        $res->assertRedirect();
        $this->assertStringContainsString('alp-report', $res->headers->get('Location'));
    }

    public function test_student_signed_forms_need_the_signed_url_but_employee_only_forms_stay_public(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $signed = $this->report($cycle);
        app(OfficerFormSigningService::class)->sign($pres, $signed, 'president', '123456');

        $this->get(route('document.verify.doc', ['type' => 'alp-report', 'id' => $signed->id]))->assertForbidden();

        $cycle2 = $this->alpCycle('Math Club');
        $plain = $this->report($cycle2);
        $this->get(route('document.verify.doc', ['type' => 'alp-report', 'id' => $plain->id]))->assertOk();
    }

    public function test_the_cycle_cover_qr_page_lists_officer_signatures_only_on_the_signed_url(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');

        $entries = collect($this->get($this->signedUrl('alp-cycle', $cycle->id))->assertOk()->viewData('entries'));
        $this->assertCount(1, $entries);
        $this->assertStringContainsString($doc->form_code ? preg_replace('/^PSHS-00-F-/', '', $doc->form_code) : '', $entries[0]['stage']);
        $this->assertStringContainsString('ALP President', $entries[0]['stage']);
        $this->assertTrue($entries[0]['valid']);

        // an older plain cover QR still opens, but never names the minor
        $this->assertCount(0, $this->get(route('document.verify.doc', ['type' => 'alp-cycle', 'id' => $cycle->id]))->assertOk()->viewData('entries'));
    }

    public function test_the_package_has_no_per_form_qr_and_the_cover_counts_the_officers(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        app(\App\Services\ALP\AlpPdfService::class)->packageHtml($cycle); // warm: no signatures yet
        $before = app(\App\Services\ALP\AlpPdfService::class)->packageHtml($cycle);
        $this->assertStringNotContainsString('Digitally Signed Document', $before);

        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        $html = app(\App\Services\ALP\AlpPdfService::class)->packageHtml($cycle->fresh());

        $this->assertStringNotContainsString('Scan the QR code to verify the signatures', $html);
        $this->assertStringContainsString('Digitally Signed Document', $html);
        $this->assertStringContainsString('1 digital signature on record', $html);
    }
}
