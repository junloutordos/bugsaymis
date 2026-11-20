<?php

namespace Tests\Feature\ALP;

use App\Mail\AlpOfficerFormReminderMail;
use App\Models\ALP\AlpActivityLog;
use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentAttendance\StudentPushService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class OfficerFormReminderTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    /** @var int[] */
    private array $pushed = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
        $this->pushed = [];
        $this->mock(StudentPushService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function (int $studentId) {
                $this->pushed[] = $studentId;

                return true;
            });
        });
    }

    private function manager(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function member(AlpProgramCycle $cycle, string $last, ?string $position = null, bool $president = false, array $attrs = []): Student
    {
        $student = $this->makeSigStudent(array_merge(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph'], $attrs));
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $m = $this->alpMember($cycle, $student);
        if ($position) {
            AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $position, 'is_president' => $president, 'sort_order' => $president ? 0 : 1]);
        }

        return $student;
    }

    private function seedForms(AlpProgramCycle $cycle): AlpReport
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'financial', 'period' => 'Q1',
            'form_code' => 'PSHS-00-F-DSA-34', 'version_no' => 2, 'revision_no' => 0, 'data' => ['total_income' => 500], 'status' => 'draft',
        ]);
    }

    private function signAll(Student $student, AlpProgramCycle $cycle, string $slot): void
    {
        $svc = app(OfficerFormSigningService::class);
        foreach (AlpDocument::where('alp_program_cycle_id', $cycle->id)->whereIn('document_type', ['application', 'constitution', 'adviser_acceptance', 'calendar'])->get() as $doc) {
            if ($slot === 'president') {
                $svc->sign($student, $doc, $slot, '123456');
            }
        }
        foreach (AlpReport::where('alp_program_cycle_id', $cycle->id)->get() as $report) {
            $svc->sign($student, $report, $slot, '123456');
        }
    }

    public function test_only_current_officers_with_pending_forms_are_notified_once_each(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->member($cycle, 'Prez', 'President', true);
        $treas = $this->member($cycle, 'Money', 'Treasurer');
        $this->member($cycle, 'Vice', 'Vice President');
        $this->member($cycle, 'Plain');
        $this->seedForms($cycle);

        $this->actingAs($this->manager())->postJson(route('alp.forms.remind-officers', $cycle))->assertOk()->assertJson(['sent' => 2]);

        $this->assertEqualsCanonicalizing([$pres->id, $treas->id], $this->pushed);
        Mail::assertSent(AlpOfficerFormReminderMail::class, 2);
        Mail::assertSent(AlpOfficerFormReminderMail::class, fn ($m) => $m->hasTo('prez@crc.pshs.edu.ph') && count($m->forms) === 5);
        Mail::assertSent(AlpOfficerFormReminderMail::class, fn ($m) => $m->hasTo('money@crc.pshs.edu.ph') && count($m->forms) === 1);
        $this->assertTrue(AlpActivityLog::where('alp_program_cycle_id', $cycle->id)->where('action', 'officer_signature_reminder')->exists());
    }

    public function test_an_officer_with_everything_signed_and_a_replaced_president_are_not_notified(): void
    {
        $cycle = $this->alpCycle();
        $old = $this->member($cycle, 'Old', 'President', true);
        $this->seedForms($cycle);
        $this->signAll($old, $cycle, 'president');
        // a different student becomes President
        AlpOfficer::where('alp_program_cycle_id', $cycle->id)->update(['is_president' => false, 'position' => 'Auditor']);
        $new = $this->member($cycle, 'New', 'President', true);

        $this->actingAs($this->manager())->postJson(route('alp.forms.remind-officers', $cycle))->assertOk()->assertJson(['sent' => 1]);

        $this->assertSame([$new->id], $this->pushed); // the old President is no longer an officer for the slot
        Mail::assertNotSent(AlpOfficerFormReminderMail::class, fn ($m) => $m->hasTo('old@crc.pshs.edu.ph'));
    }

    public function test_a_signed_off_cycle_sends_nothing_and_does_not_spend_the_cooldown(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->member($cycle, 'Prez', 'President', true);
        $this->seedForms($cycle);
        $this->signAll($pres, $cycle, 'president');

        $this->actingAs($this->manager())->postJson(route('alp.forms.remind-officers', $cycle))->assertOk()->assertJson(['sent' => 0]);

        $this->assertFalse(Cache::has('alp-remind-officers:'.$cycle->id));
        $this->assertSame([], $this->pushed);
        Mail::assertNotSent(AlpOfficerFormReminderMail::class);
    }

    public function test_a_user_who_cannot_manage_the_cycle_gets_403(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Prez', 'President', true);
        $this->seedForms($cycle);

        $this->actingAs(User::factory()->create())->postJson(route('alp.forms.remind-officers', $cycle))->assertForbidden();

        $this->assertSame([], $this->pushed);
        Mail::assertNothingSent();
    }

    public function test_a_second_reminder_within_six_hours_is_refused_then_allowed_later(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Prez', 'President', true);
        $this->seedForms($cycle);
        $manager = $this->manager();

        $this->actingAs($manager)->postJson(route('alp.forms.remind-officers', $cycle))->assertOk();
        $this->actingAs($manager)->postJson(route('alp.forms.remind-officers', $cycle))->assertStatus(429);

        $this->travel(7)->hours();
        $this->actingAs($manager)->postJson(route('alp.forms.remind-officers', $cycle))->assertOk();
    }

    public function test_a_blank_email_skips_the_mail_and_a_push_failure_does_not_abort(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Prez', 'President', true, ['student_email' => '']);
        $this->member($cycle, 'Money', 'Treasurer');
        $this->seedForms($cycle);
        $this->mock(StudentPushService::class, fn ($m) => $m->shouldReceive('send')->andThrow(new \RuntimeException('fcm down')));

        $this->actingAs($this->manager())->postJson(route('alp.forms.remind-officers', $cycle))->assertOk()->assertJson(['sent' => 2]);

        Mail::assertSent(AlpOfficerFormReminderMail::class, 1);
        Mail::assertSent(AlpOfficerFormReminderMail::class, fn ($m) => $m->hasTo('money@crc.pshs.edu.ph'));
    }

    public function test_the_reminder_email_renders_the_forms_and_the_stale_hint(): void
    {
        $student = $this->makeSigStudent(['lastname' => 'Prez', 'firstname' => 'Off', 'student_email' => 'prez@crc.pshs.edu.ph']);
        $html = (new AlpOfficerFormReminderMail($student, [
            ['title' => 'Constitution and By-Laws', 'form_code' => 'PSHS-00-F-DSA-25', 'slot' => 'president', 'stale' => true],
            ['title' => 'Financial Report', 'form_code' => 'PSHS-00-F-DSA-34', 'slot' => 'treasurer', 'stale' => false],
        ], 'Robotics Club'))->render();

        $this->assertStringContainsString('Robotics Club', $html);
        $this->assertStringContainsString('Constitution and By-Laws', $html);
        $this->assertStringContainsString('as ALP Treasurer', $html);
        $this->assertStringContainsString('changed since you signed', $html);
        $this->assertStringContainsString('/student-portal/alp', $html);
    }
}
