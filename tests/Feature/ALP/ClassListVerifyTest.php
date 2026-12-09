<?php

namespace Tests\Feature\ALP;

use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ClassListVerifyTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
    }

    /** The QR on the printed class list carries a signed URL: the id alone is not enough to read the page. */
    private function pageUrl($cycle): string
    {
        return URL::signedRoute('document.verify.doc', ['type' => 'alp-class-list', 'id' => $cycle->id]);
    }

    private function signedMember($cycle, string $last, array $attrs = []): array
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Verify', 'student_email' => strtolower($last).'@crc.pshs.edu.ph'] + $attrs);
        $membership = $this->alpMember($cycle, $student);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $sig = app(ClassListSigningService::class)->sign($student, $membership, '123456');

        return [$student, $membership, $sig];
    }

    public function test_the_public_page_lists_each_student_signature_with_name_and_validity_only(): void
    {
        $cycle = $this->alpCycle('Robotics Club');
        $this->signedMember($cycle, 'Alpha');
        $this->signedMember($cycle, 'Bravo');

        $response = $this->get($this->pageUrl($cycle));

        $response->assertOk()
            ->assertSee('Official Class List')
            ->assertSee('VERIFY ALPHA')
            ->assertSee('VERIFY BRAVO')
            ->assertSee('Signatures Verified')
            ->assertSee('All 2 digital signature(s) are authentic')
            ->assertDontSee('Signature Invalid')
            ->assertDontSee('data:image/png'); // no signature image on the public page
    }

    public function test_a_tampered_signature_shows_as_invalid(): void
    {
        $cycle = $this->alpCycle();
        [, , $sig] = $this->signedMember($cycle, 'Alpha');
        DigitalSignature::whereKey($sig->id)->update(['document_hash' => str_repeat('c', 64)]);

        $this->get($this->pageUrl($cycle))
            ->assertOk()->assertSee('Signature Invalid');
    }

    public function test_an_employee_with_the_same_numeric_id_is_never_shown_as_the_signer(): void
    {
        DB::table('students')->where('id', 888003)->delete();
        User::factory()->create(['id' => 888003, 'name' => 'Employee Impostor']);
        $cycle = $this->alpCycle();
        $this->signedMember($cycle, 'Samenumber', ['id' => 888003, 'pisaysystemID' => 'PSX888003']);

        $this->get($this->pageUrl($cycle))
            ->assertOk()->assertSee('VERIFY SAMENUMBER')->assertDontSee('Employee Impostor');
    }

    public function test_an_unknown_cycle_is_a_404(): void
    {
        $this->get(URL::signedRoute('document.verify.doc', ['type' => 'alp-class-list', 'id' => 999999]))->assertNotFound();
    }

    public function test_the_page_cannot_be_read_without_the_signed_link(): void
    {
        $cycle = $this->alpCycle();
        $this->signedMember($cycle, 'Alpha');

        $this->get(route('document.verify.doc', ['type' => 'alp-class-list', 'id' => $cycle->id]))->assertForbidden();
        $this->get($this->pageUrl($cycle).'x')->assertForbidden(); // tampered signature
    }

    public function test_the_generic_token_page_never_shows_an_employee_for_a_student_signature(): void
    {
        DB::table('students')->where('id', 888004)->delete();
        User::factory()->create(['id' => 888004, 'name' => 'Employee Impostor', 'position' => 'Registrar Aide']);
        $cycle = $this->alpCycle();
        [, , $sig] = $this->signedMember($cycle, 'Tokentest', ['id' => 888004, 'pisaysystemID' => 'PSX888004']);

        $response = $this->get(route('document.verify', $sig->verification_token));

        $response->assertRedirectContains('alp-class-list');
        $this->assertStringNotContainsString('Employee Impostor', (string) $response->getContent());
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('VERIFY TOKENTEST')->assertDontSee('Employee Impostor');
    }

    public function test_a_double_tap_that_left_two_rows_is_listed_once(): void
    {
        $cycle = $this->alpCycle();
        [$student, $membership] = $this->signedMember($cycle, 'Twice');
        app(\App\Services\DigitalSignatureService::class)->signAsStudent(
            $student, \App\Models\ALP\AlpMembership::class, $membership->id, 'Official Class List',
            app(ClassListSigningService::class)->canonicalContent($membership),
            ['stage' => 'class_list_member', 'cycle_id' => $cycle->id],
        );

        $html = $this->get($this->pageUrl($cycle))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'VERIFY TWICE'));
        $this->assertStringContainsString('All 1 digital signature(s)', $html);
    }
}
