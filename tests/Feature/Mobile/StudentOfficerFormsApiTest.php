<?php

namespace Tests\Feature\Mobile;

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

class StudentOfficerFormsApiTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private const BASE = '/api/mobile/student/alp/forms';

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
        $m = $this->alpMember($cycle, $student);
        if ($position) {
            AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $position, 'is_president' => $president, 'sort_order' => $president ? 0 : 1]);
        }

        return $student;
    }

    private function auth(Student $student): array
    {
        // The auth guard (and default headers) live for the whole test. Mint the token first, then reset both.
        $header = 'Bearer '.$student->createToken('t'.uniqid())->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return ['Authorization' => $header];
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

    public function test_the_alp_payload_lists_officer_forms_only_for_officers(): void
    {
        $cycle = $this->alpCycle();
        $treas = $this->officer($cycle, 'Money', 'Treasurer');
        $plain = $this->officer($cycle, 'Plain', null);
        $report = $this->report($cycle);

        $mine = $this->withHeaders($this->auth($treas))->getJson('/api/mobile/student/alp')->assertOk()->json('officer_forms');
        $none = $this->withHeaders($this->auth($plain))->getJson('/api/mobile/student/alp')->assertOk()->json('officer_forms');

        $this->assertCount(1, $mine);
        $this->assertSame('report:'.$report->id, $mine[0]['key']);
        $this->assertSame('treasurer', $mine[0]['slot']);
        $this->assertSame('awaiting', $mine[0]['status']);
        $this->assertSame([], $none);
    }

    public function test_the_president_signs_and_refusals_hold(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $plain = $this->officer($cycle, 'Plain', null);
        $doc = $this->doc($cycle, 'application');
        $url = self::BASE.'/document/'.$doc->id.'/sign';

        $this->withHeaders($this->auth($pres))->postJson($url, ['slot' => 'president', 'pin' => '000000'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->withHeaders($this->auth($pres))->postJson($url, ['slot' => 'president', 'pin' => 'passkey'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->withHeaders($this->auth($plain))->postJson($url, ['slot' => 'president', 'pin' => '123456'])->assertForbidden();
        $this->withHeaders($this->auth($pres))->postJson($url, ['slot' => 'secretary', 'pin' => '123456'])->assertStatus(422);
        $this->assertSame(0, DigitalSignature::count());

        $this->withHeaders($this->auth($pres))->postJson($url, ['slot' => 'president', 'pin' => '123456'])->assertOk()->assertJsonStructure(['ok', 'signed_at']);
        $this->withHeaders($this->auth($pres))->postJson($url, ['slot' => 'president', 'pin' => 'ignored'])->assertOk();
        $this->assertSame(1, DigitalSignature::count());

        $row = collect($this->withHeaders($this->auth($pres))->getJson('/api/mobile/student/alp')->json('officer_forms'))->firstWhere('key', 'document:'.$doc->id);
        $this->assertSame('signed', $row['status']);
    }

    public function test_unauthenticated_and_unknown_types_are_refused(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson(self::BASE.'/document/'.$doc->id.'/sign', ['slot' => 'president', 'pin' => '123456'])->assertUnauthorized();
        $this->withHeaders($this->auth($pres))->postJson(self::BASE.'/bogus/'.$doc->id.'/sign', ['slot' => 'president', 'pin' => '123456'])->assertNotFound();
    }

    public function test_preview_is_a_pdf_scoped_to_the_officers_own_forms(): void
    {
        $cycle = $this->alpCycle();
        $other = $this->alpCycle('Other Club');
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $plain = $this->officer($cycle, 'Plain', null);
        $mine = $this->doc($cycle, 'application');
        $theirs = $this->doc($other, 'application');

        $ok = $this->withHeaders($this->auth($pres))->get(self::BASE.'/document/'.$mine->id.'/preview');
        $ok->assertOk();
        $this->assertSame('application/pdf', $ok->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $ok->getContent());

        $this->withHeaders($this->auth($pres))->get(self::BASE.'/document/'.$theirs->id.'/preview')->assertForbidden();
        $this->withHeaders($this->auth($plain))->get(self::BASE.'/document/'.$mine->id.'/preview')->assertForbidden();
    }

    public function test_page_loads_and_previews_are_outside_the_signing_throttle(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'application');
        $headers = $this->auth($pres);

        for ($i = 0; $i < 14; $i++) {
            $this->withHeaders($headers)->get(self::BASE.'/document/'.$doc->id.'/preview')->assertOk();
        }
    }
}
