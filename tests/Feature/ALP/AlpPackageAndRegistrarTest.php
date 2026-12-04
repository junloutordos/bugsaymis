<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use App\Services\ALP\AlpWorkflowService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

/**
 * (1) The QMS package must print the President's e-signature like the single-form view does.
 * (2) Form 28 always prints the pinned Campus Registrar; her signature shows only when her own account or the
 *     Registrar's Office account certified — never when an Administrator (or anyone else) did.
 */
class AlpPackageAndRegistrarTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private const IMG = 'data:image/png;base64,';

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function registrarUser(string $email, string $name): User
    {
        $path = 'signatures/'.md5($email).'.png';
        Storage::disk('s3')->put($path, $this->strokePng());
        $user = User::factory()->create(['email' => $email, 'name' => $name]);
        $user->forceFill(['electronic_signature' => $path])->save();

        return $user;
    }

    private function officer(AlpProgramCycle $cycle, string $position, bool $president = false): array
    {
        $student = $this->makeSigStudent(['lastname' => 'Prez'.uniqid(), 'firstname' => 'Off', 'student_email' => uniqid().'@crc.pshs.edu.ph']);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $m = $this->alpMember($cycle, $student);
        $officer = AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $position, 'is_president' => $president, 'sort_order' => $president ? 0 : 1]);

        return [$student, $officer];
    }

    private function certify(AlpOfficer $officer, User $by): void
    {
        $officer->update(['registrar_status' => 'certified', 'registrar_remark' => 'verified_eligible', 'certified_by' => $by->id, 'certified_at' => now()]);
        app(AlpWorkflowService::class)->signOfficerCertification($officer->fresh(), $by);
    }

    private function form28(AlpProgramCycle $cycle): string
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $doc = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'officer_certification')->firstOrFail();

        return app(AlpPdfService::class)->documentHtml($doc->fresh());
    }

    public function test_the_package_prints_the_president_signature_and_verify_footer(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->officer($cycle, 'President', true);
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $doc = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'application')->firstOrFail();
        $service = app(AlpPdfService::class);

        $baseline = substr_count($service->packageHtml($cycle->fresh()), self::IMG);
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        $html = $service->packageHtml($cycle->fresh());

        $this->assertSame($baseline + 1, substr_count($html, self::IMG));
        // the officer's verification is the cover/cycle QR now, never a per-form QR above the signature
        $this->assertStringNotContainsString('E-signed by the ALP officer', $html);
        $this->assertStringContainsString('Digitally Signed Document', $html);
        $this->assertStringStartsWith('%PDF', $service->package($cycle->fresh()));
    }

    public function test_form_28_prints_the_pinned_registrar_and_her_signature_when_the_office_account_certified(): void
    {
        $this->registrarUser('mdmallonga@crc.pshs.edu.ph', 'Mallonga, Marife D.');
        $office = $this->registrarUser('registrar@crc.pshs.edu.ph', "Registrar's Office Caraga Region Campus");
        $cycle = $this->alpCycle();
        [, $officer] = $this->officer($cycle, 'President', true);

        $before = $this->form28($cycle);
        $this->certify($officer, $office);
        $html = $this->form28($cycle);

        $this->assertStringContainsString('MARIFE D. MALLONGA', $html);
        $this->assertStringNotContainsString("REGISTRAR'S OFFICE", strtoupper(html_entity_decode($html)));
        $this->assertSame(substr_count($before, self::IMG) + 1, substr_count($html, self::IMG));
    }

    public function test_form_28_shows_her_signature_when_her_own_account_certified(): void
    {
        $mallonga = $this->registrarUser('mdmallonga@crc.pshs.edu.ph', 'Mallonga, Marife D.');
        $this->registrarUser('registrar@crc.pshs.edu.ph', "Registrar's Office Caraga Region Campus");
        $cycle = $this->alpCycle();
        [, $officer] = $this->officer($cycle, 'President', true);
        $before = $this->form28($cycle);

        $this->certify($officer, $mallonga);

        $this->assertSame(substr_count($before, self::IMG) + 1, substr_count($this->form28($cycle), self::IMG));
    }

    public function test_an_administrators_certification_never_prints_a_registrar_signature_but_the_name_stays(): void
    {
        $this->registrarUser('mdmallonga@crc.pshs.edu.ph', 'Mallonga, Marife D.');
        $this->registrarUser('registrar@crc.pshs.edu.ph', "Registrar's Office Caraga Region Campus");
        $admin = $this->registrarUser('admin@crc.pshs.edu.ph', 'Bermoy, Lyndon R.');
        $cycle = $this->alpCycle();
        [, $officer] = $this->officer($cycle, 'President', true);
        $before = $this->form28($cycle);

        $this->certify($officer, $admin);
        $html = $this->form28($cycle);

        $this->assertSame(substr_count($before, self::IMG), substr_count($html, self::IMG));
        $this->assertStringContainsString('MARIFE D. MALLONGA', $html);
        $this->assertStringNotContainsString('BERMOY', strtoupper($html));
    }

    public function test_a_later_administrator_certification_does_not_hide_the_registrars_earlier_one(): void
    {
        $this->registrarUser('mdmallonga@crc.pshs.edu.ph', 'Mallonga, Marife D.');
        $office = $this->registrarUser('registrar@crc.pshs.edu.ph', "Registrar's Office Caraga Region Campus");
        $admin = $this->registrarUser('admin@crc.pshs.edu.ph', 'Bermoy, Lyndon R.');
        $cycle = $this->alpCycle();
        [, $first] = $this->officer($cycle, 'President', true);
        [, $second] = $this->officer($cycle, 'Treasurer');
        $before = $this->form28($cycle);

        $this->certify($first, $office);
        $this->travel(1)->hours();
        $this->certify($second, $admin);

        $this->assertSame(substr_count($before, self::IMG) + 1, substr_count($this->form28($cycle), self::IMG));
    }
}
