<?php

namespace Tests\Feature\StudentSignature;

use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SignerTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
    }

    private function row(int $signerId, ?string $signerType = null): DigitalSignature
    {
        return DigitalSignature::create(array_filter([
            'signable_type' => 'App\Models\ALP\AlpMembership',
            'signable_id' => 1,
            'signer_id' => $signerId,
            'signer_type' => $signerType,
            'document_hash' => str_repeat('a', 64),
            'signature' => 'sig',
            'signature_type' => 'hmac',
            'verification_token' => (string) Str::uuid(),
            'document_title' => 'Test',
            'signed_at' => now(),
        ], fn ($v) => $v !== null));
    }

    public function test_existing_style_rows_default_to_user_signer_type(): void
    {
        $user = User::factory()->create();

        $sig = $this->row($user->id)->fresh();

        $this->assertSame(User::class, $sig->signer_type);
        $this->assertFalse($sig->isStudentSigned());
    }

    public function test_student_signature_row_can_be_inserted_without_a_matching_user(): void
    {
        $sig = $this->row(987654, Student::class)->fresh();

        $this->assertTrue($sig->isStudentSigned());
        $this->assertSame(987654, (int) $sig->signer_id);
    }

    public function test_same_numeric_id_student_and_user_are_never_confused(): void
    {
        DB::table('students')->where('id', 888001)->delete();
        $user = User::factory()->create(['id' => 888001, 'name' => 'Employee Eight']);
        DB::table('students')->insert(['id' => 888001, 'lastname' => 'Student', 'firstname' => 'Eight', 'status' => 'active']);

        $userSig = $this->row(888001);
        $studentSig = $this->row(888001, Student::class);

        $this->assertInstanceOf(User::class, $userSig->fresh()->signerModel());
        $this->assertInstanceOf(Student::class, $studentSig->fresh()->signerModel());
        $this->assertSame('Employee Eight', $userSig->fresh()->signerModel()->name);
        $this->assertSame([$studentSig->id], DigitalSignature::signedByStudents()->pluck('id')->all());
        $this->assertSame([$userSig->id], DigitalSignature::signedByUsers()->pluck('id')->all());
    }
}
