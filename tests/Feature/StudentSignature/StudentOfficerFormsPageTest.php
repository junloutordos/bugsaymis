<?php

namespace Tests\Feature\StudentSignature;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\DigitalSignature;
use App\Models\Student;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class StudentOfficerFormsPageTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function officer(AlpProgramCycle $cycle, string $last, ?string $position, bool $president = false): Student
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $membership = $this->alpMember($cycle, $student);
        if ($position) {
            AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id, 'position' => $position, 'is_president' => $president, 'sort_order' => 0]);
        }

        return $student;
    }

    private function as(Student $student, array $extra = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withSession(['student_pisaysystemID' => $student->pisaysystemID] + $extra);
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

    public function test_a_non_officer_sees_no_officer_forms(): void
    {
        $cycle = $this->alpCycle();
        $plain = $this->officer($cycle, 'Plain', null);

        $props = $this->as($plain)->get(route('student-portal.alp'))->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['officerForms']);
    }

    public function test_the_president_sees_the_forms_awaiting_their_signature(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $this->doc($cycle, 'application');
        $report = $this->report($cycle);

        $forms = collect($this->as($pres)->get(route('student-portal.alp'))->viewData('page')['props']['officerForms']);

        $this->assertTrue($forms->contains('key', 'document:'.AlpDocument::where('document_type', 'application')->value('id')));
        $this->assertTrue($forms->contains(fn ($f) => $f['key'] === 'report:'.$report->id && $f['slot'] === 'president'));
        $this->assertSame(['awaiting'], $forms->pluck('status')->unique()->values()->all());
    }

    public function test_the_president_signs_a_form_and_it_flips_to_signed(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');

        $this->as($pres)->postJson(route('student-portal.alp.forms.sign', ['type' => 'document', 'id' => $doc->id]), ['slot' => 'president', 'pin' => '123456'])
            ->assertOk()->assertJsonStructure(['ok', 'signed_at']);

        $row = collect($this->as($pres)->get(route('student-portal.alp'))->viewData('page')['props']['officerForms'])->firstWhere('key', 'document:'.$doc->id);
        $this->assertSame('signed', $row['status']);
        $this->assertSame(1, DigitalSignature::count());
    }

    public function test_signing_refusals(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $plain = $this->officer($cycle, 'Plain', null);
        $doc = $this->doc($cycle, 'application');
        $url = route('student-portal.alp.forms.sign', ['type' => 'document', 'id' => $doc->id]);

        $this->as($pres)->postJson($url, ['slot' => 'president', 'pin' => '000000'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->as($plain)->postJson($url, ['slot' => 'president', 'pin' => '123456'])->assertForbidden();
        $this->as($pres)->postJson($url, ['slot' => 'secretary', 'pin' => '123456'])->assertStatus(422);
        $this->postJson(route('student-portal.alp.forms.sign', ['type' => 'bogus', 'id' => 1]), ['slot' => 'president', 'pin' => '1'])->assertNotFound();
        // (impersonation last: the session flag would otherwise carry over into the calls above)
        $this->as($pres, ['student_impersonated_by' => 1])->postJson($url, ['slot' => 'president', 'pin' => '123456'])->assertForbidden();
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_editing_after_signing_shows_changed_since_you_signed(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        $this->as($pres)->postJson(route('student-portal.alp.forms.sign', ['type' => 'document', 'id' => $doc->id]), ['slot' => 'president', 'pin' => '123456'])->assertOk();

        $doc->content = ['a2_active_members' => 'Edited later'];
        $doc->save();

        $row = collect($this->as($pres)->get(route('student-portal.alp'))->viewData('page')['props']['officerForms'])->firstWhere('key', 'document:'.$doc->id);
        $this->assertSame('stale', $row['status']);
    }

    public function test_preview_streams_a_pdf_for_an_own_cycle_form_only(): void
    {
        $cycle = $this->alpCycle();
        $other = $this->alpCycle('Other Club');
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $plain = $this->officer($cycle, 'Plain', null);
        $mine = $this->doc($cycle, 'application');
        $theirs = $this->doc($other, 'application');

        $ok = $this->as($pres)->get(route('student-portal.alp.forms.preview', ['type' => 'document', 'id' => $mine->id]));
        $ok->assertOk();
        $this->assertSame('application/pdf', $ok->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $ok->getContent());

        $this->as($pres)->get(route('student-portal.alp.forms.preview', ['type' => 'document', 'id' => $theirs->id]))->assertForbidden();
        $this->as($plain)->get(route('student-portal.alp.forms.preview', ['type' => 'document', 'id' => $mine->id]))->assertForbidden();
    }
}
