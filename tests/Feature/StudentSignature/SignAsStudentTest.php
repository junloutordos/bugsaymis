<?php

namespace Tests\Feature\StudentSignature;

use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class SignAsStudentTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use MakesStudentSignatureFixtures, RefreshDatabase;

    private DigitalSignatureService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        $this->svc = app(DigitalSignatureService::class);
    }

    public function test_creates_a_student_signed_row_that_verifies(): void
    {
        $student = $this->makeSigStudent();

        $sig = $this->svc->signAsStudent($student, 'App\Models\ALP\AlpMembership', 42, 'Official Class List', 'payload', ['stage' => 'class_list_member']);

        $this->assertTrue($sig->isStudentSigned());
        $this->assertSame($student->id, (int) $sig->signer_id);
        $this->assertSame(64, strlen($sig->document_hash));
        $this->assertSame(['stage' => 'class_list_member'], $sig->metadata);
        $this->assertSame($sig->id, $this->svc->verify($sig->verification_token)?->id);
    }

    public function test_locked_student_cannot_sign_and_no_row_is_written(): void
    {
        $student = $this->makeSigStudent();
        app(StudentSignatureCredentialService::class)->lock($student);

        try {
            $this->svc->signAsStudent($student, 'App\Models\ALP\AlpMembership', 42, 'Official Class List', 'payload');
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_tampering_with_the_stored_hash_breaks_verification(): void
    {
        $sig = $this->svc->signAsStudent($this->makeSigStudent(), 'App\Models\ALP\AlpMembership', 42, 'Official Class List', 'payload');

        DigitalSignature::whereKey($sig->id)->update(['document_hash' => str_repeat('b', 64)]);

        $this->assertNull($this->svc->verify($sig->verification_token));
    }

    public function test_employee_signing_is_unchanged(): void
    {
        $user = User::factory()->create();

        $sig = $this->svc->sign($user, 'App\Models\ALP\AlpProgramCycle', 7, 'Cycle', 'payload', ['stage' => 'alp_coordinator']);

        $this->assertSame(User::class, $sig->fresh()->signer_type);
        $this->assertFalse($sig->isStudentSigned());
        $this->assertNotNull($this->svc->verify($sig->verification_token));
    }
}
