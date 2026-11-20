<?php

namespace Tests\Feature\StudentSignature;

use App\Models\DigitalSignature;
use App\Models\Student;
use App\Models\StudentSignatureEvent;
use App\Models\User;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ClassListSigningTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private ClassListSigningService $svc;
    private StudentSignatureImageService $images;
    private StudentSignatureCredentialService $creds;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        $this->svc = app(ClassListSigningService::class);
        $this->images = app(StudentSignatureImageService::class);
        $this->creds = app(StudentSignatureCredentialService::class);
    }

    /** A student with a saved signature image and PIN '123456'. */
    private function readyStudent(array $attrs = []): Student
    {
        $student = $this->makeSigStudent($attrs);
        $this->images->store($student, $this->strokePng(), 'drawn');
        $this->creds->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);

        return $student;
    }

    private function assertValidation(callable $fn, string $key): void
    {
        try {
            $fn();
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    public function test_signs_the_own_active_membership(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $sig = $this->svc->sign($student, $member, '123456');

        $this->assertTrue($sig->isStudentSigned());
        $this->assertSame($member->id, (int) $sig->signable_id);
        $this->assertSame('class_list_member', $sig->metadata['stage']);
        $this->assertSame($this->images->current($student)->id, $sig->metadata['image_id']);
        $this->assertSame(hash('sha256', $this->svc->canonicalContent($member)), $sig->document_hash);
        $this->assertTrue(StudentSignatureEvent::where('student_id', $student->id)->where('action', 'alp.class_list_signed')->exists());
    }

    public function test_cannot_sign_another_students_membership(): void
    {
        $owner = $this->readyStudent();
        $other = $this->readyStudent(['student_email' => 'other.cls@crc.pshs.edu.ph']);
        $member = $this->alpMember($this->alpCycle(), $owner);

        try {
            $this->svc->sign($other, $member, '123456');
            $this->fail('Expected a 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_cannot_sign_a_non_active_membership(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student, 'withdrawn');

        $this->assertValidation(fn () => $this->svc->sign($student, $member, '123456'), 'status');
    }

    public function test_needs_a_saved_signature_image_and_a_pin(): void
    {
        $cycle = $this->alpCycle();
        $noImage = $this->makeSigStudent(['student_email' => 'noimg.cls@crc.pshs.edu.ph']);
        $this->creds->setPin($noImage, '123456');
        $this->assertValidation(fn () => $this->svc->sign($noImage, $this->alpMember($cycle, $noImage), '123456'), 'signature');

        $noPin = $this->makeSigStudent(['student_email' => 'nopin.cls@crc.pshs.edu.ph']);
        $this->images->store($noPin, $this->strokePng(), 'drawn');
        $this->assertValidation(fn () => $this->svc->sign($noPin, $this->alpMember($cycle, $noPin), '123456'), 'signature');
    }

    public function test_wrong_pin_is_refused_and_the_sixth_attempt_is_refused_even_if_correct(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        for ($i = 0; $i < 5; $i++) {
            $this->assertValidation(fn () => $this->svc->sign($student, $member, '000000'), 'pin');
        }
        $this->assertValidation(fn () => $this->svc->sign($student, $member, '123456'), 'pin');
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_the_passkey_sentinel_is_just_a_wrong_pin_for_students(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $this->assertValidation(fn () => $this->svc->sign($student, $member, 'passkey'), 'pin');
    }

    public function test_signing_twice_returns_the_same_single_signature(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $first = $this->svc->sign($student, $member, '123456');
        $second = $this->svc->sign($student, $member, 'ignored-when-already-signed');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DigitalSignature::count());
    }

    public function test_a_replaced_signature_image_does_not_change_an_already_signed_form(): void
    {
        $student = $this->readyStudent();
        $cycle = $this->alpCycle();
        $member = $this->alpMember($cycle, $student);
        $signedWith = $this->images->current($student);
        $this->svc->sign($student, $member, '123456');

        $this->travel(2)->seconds();
        $this->images->store($student, $this->strokePng('white', 300, 140), 'uploaded');

        $row = $this->svc->signedMap($cycle)[$member->id];
        $this->assertSame($this->images->dataUri($signedWith), $row['image']);
    }

    public function test_signed_map_uses_one_signature_query_and_progress_counts_only_active_members(): void
    {
        $cycle = $this->alpCycle();
        $signed = $this->readyStudent();
        $unsigned = $this->readyStudent(['student_email' => 'u.cls@crc.pshs.edu.ph']);
        $left = $this->readyStudent(['student_email' => 'l.cls@crc.pshs.edu.ph']);
        $m1 = $this->alpMember($cycle, $signed);
        $m2 = $this->alpMember($cycle, $unsigned);
        $this->alpMember($cycle, $left, 'withdrawn');
        $this->svc->sign($signed, $m1, '123456');

        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'from `digital_signatures`')) {
                $queries++;
            }
        });
        $map = $this->svc->signedMap($cycle);

        $this->assertSame(1, $queries);
        $this->assertSame([$m1->id], array_keys($map));
        $this->assertSame(['signed' => 1, 'total' => 2, 'unsigned_membership_ids' => [$m2->id]], $this->svc->progress($cycle));
    }

    public function test_an_employee_signature_with_the_same_numeric_id_is_never_counted_as_the_students(): void
    {
        DB::table('students')->where('id', 888002)->delete();
        DB::table('students')->insert(['id' => 888002, 'pisaysystemID' => 'PSX888002', 'lastname' => 'Same', 'firstname' => 'Id', 'status' => 'active', 'student_email' => 's888002@crc.pshs.edu.ph']);
        $student = Student::find(888002);
        $user = User::factory()->create(['id' => 888002]);
        $cycle = $this->alpCycle();
        $member = $this->alpMember($cycle, $student);

        DigitalSignature::create([
            'signable_type' => 'App\Models\ALP\AlpMembership', 'signable_id' => $member->id,
            'signer_id' => $user->id, 'document_hash' => str_repeat('a', 64), 'signature' => 'x',
            'signature_type' => 'hmac', 'verification_token' => (string) Str::uuid(),
            'document_title' => 'Employee row', 'metadata' => ['stage' => 'class_list_member'], 'signed_at' => now(),
        ]);

        $this->assertSame([], $this->svc->signedMap($cycle));
        $this->assertSame(0, $this->svc->progress($cycle)['signed']);
    }

    public function test_a_failed_attempt_is_audited_without_a_notice_email(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $this->assertValidation(fn () => $this->svc->sign($student, $member, '000000'), 'pin');

        $this->assertTrue(StudentSignatureEvent::where('student_id', $student->id)->where('action', 'alp.class_list_sign_failed')->exists());
    }

    public function test_after_too_many_wrong_pins_the_student_is_told_to_wait(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);
        for ($i = 0; $i < 5; $i++) {
            $this->assertValidation(fn () => $this->svc->sign($student, $member, '000000'), 'pin');
        }

        try {
            $this->svc->sign($student, $member, '123456');
            $this->fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('wait', $e->errors()['pin'][0]);
        }
    }
}
