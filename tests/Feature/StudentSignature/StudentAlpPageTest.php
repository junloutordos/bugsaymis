<?php

namespace Tests\Feature\StudentSignature;

use App\Models\DigitalSignature;
use App\Models\Student;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class StudentAlpPageTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function readyStudent(array $attrs = []): Student
    {
        $student = $this->makeSigStudent($attrs);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);

        return $student;
    }

    private function as(Student $student, array $extra = [])
    {
        return $this->withSession(['student_pisaysystemID' => $student->pisaysystemID] + $extra);
    }

    public function test_requires_a_student_portal_session(): void
    {
        $this->get(route('student-portal.alp'))->assertRedirect(route('student-portal.login'));
    }

    public function test_lists_only_the_students_active_memberships(): void
    {
        $student = $this->readyStudent();
        $other = $this->readyStudent(['student_email' => 'o.alp@crc.pshs.edu.ph']);
        $cycle = $this->alpCycle('Robotics Club');
        $mine = $this->alpMember($cycle, $student);
        $this->alpMember($cycle, $other);

        $page = $this->as($student)->get(route('student-portal.alp'))->assertOk()->viewData('page');

        $this->assertSame('StudentPortal/Alp', $page['component']);
        $memberships = $page['props']['memberships'];
        $this->assertCount(1, $memberships);
        $this->assertSame($mine->id, $memberships[0]['id']);
        $this->assertSame('Robotics Club', $memberships[0]['program']);
        $this->assertFalse($memberships[0]['signed']);
        $this->assertTrue($memberships[0]['can_sign']);
        $this->assertTrue($page['props']['setupComplete']);
    }

    public function test_a_withdrawn_membership_is_not_listed(): void
    {
        $student = $this->readyStudent();
        $this->alpMember($this->alpCycle(), $student, 'withdrawn');

        $page = $this->as($student)->get(route('student-portal.alp'))->viewData('page');

        $this->assertSame([], $page['props']['memberships']);
    }

    public function test_without_setup_the_page_says_so_and_signing_is_blocked(): void
    {
        $student = $this->makeSigStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $page = $this->as($student)->get(route('student-portal.alp'))->viewData('page');

        $this->assertFalse($page['props']['setupComplete']);
        $this->assertFalse($page['props']['memberships'][0]['can_sign']);
        $this->assertNotEmpty($page['props']['memberships'][0]['blocked_reason']);
        $this->as($student)->postJson(route('student-portal.alp.sign', $member), ['pin' => '123456'])
            ->assertStatus(422)->assertJsonValidationErrors('signature');
    }

    public function test_sign_creates_one_signature_and_the_page_then_shows_it_signed(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $this->as($student)->postJson(route('student-portal.alp.sign', $member), ['pin' => '123456'])
            ->assertOk()->assertJsonStructure(['ok', 'signed_at']);
        $this->as($student)->postJson(route('student-portal.alp.sign', $member), ['pin' => 'whatever'])->assertOk();

        $this->assertSame(1, DigitalSignature::count());
        $row = $this->as($student)->get(route('student-portal.alp'))->viewData('page')['props']['memberships'][0];
        $this->assertTrue($row['signed']);
        $this->assertNotNull($row['signed_at']);
        $this->assertFalse($row['can_sign']);
    }

    public function test_wrong_pin_and_other_students_membership_are_refused(): void
    {
        $student = $this->readyStudent();
        $other = $this->readyStudent(['student_email' => 'o2.alp@crc.pshs.edu.ph']);
        $mine = $this->alpMember($this->alpCycle(), $student);
        $theirs = $this->alpMember($this->alpCycle('Math Club'), $other);

        $this->as($student)->postJson(route('student-portal.alp.sign', $mine), ['pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->as($student)->postJson(route('student-portal.alp.sign', $theirs), ['pin' => '123456'])->assertForbidden();
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_impersonating_admin_cannot_sign(): void
    {
        $student = $this->readyStudent();
        $member = $this->alpMember($this->alpCycle(), $student);

        $this->as($student, ['student_impersonated_by' => 1])
            ->postJson(route('student-portal.alp.sign', $member), ['pin' => '123456'])->assertForbidden();

        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_dashboard_reports_how_many_class_lists_need_the_students_signature(): void
    {
        $student = $this->readyStudent();
        $this->alpMember($this->alpCycle(), $student);

        $props = $this->as($student)->get(route('student-portal.dashboard'))->assertOk()->viewData('page')['props'];

        $this->assertSame(['enlisted' => true, 'needs_signature' => 1], $props['alp']);
    }
}
