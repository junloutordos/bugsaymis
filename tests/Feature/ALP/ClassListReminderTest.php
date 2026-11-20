<?php

namespace Tests\Feature\ALP;

use App\Mail\AlpClassListReminderMail;
use App\Models\ALP\AlpActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentAttendance\StudentPushService;
use App\Services\StudentSignature\ClassListSigningService;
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

class ClassListReminderTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    /** @var int[] student ids the (mocked) push service was asked to notify */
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

    private function member($cycle, string $last, bool $sign = false, string $status = 'active', array $attrs = []): array
    {
        $student = $this->makeSigStudent(array_merge(['lastname' => $last, 'firstname' => 'Remind', 'student_email' => strtolower($last).'@crc.pshs.edu.ph'], $attrs));
        $membership = $this->alpMember($cycle, $student, $status);
        if ($sign) {
            app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
            app(StudentSignatureCredentialService::class)->setPin($student, '123456');
            RateLimiter::clear('student-signature-pin:'.$student->id);
            app(ClassListSigningService::class)->sign($student, $membership, '123456');
        }

        return [$student, $membership];
    }

    public function test_show_reports_who_signed_and_the_progress(): void
    {
        $cycle = $this->alpCycle();
        [, $signedM] = $this->member($cycle, 'Alpha', true);
        [, $plainM] = $this->member($cycle, 'Bravo');

        $props = $this->actingAs($this->manager())->get(route('alp.cycles.show', $cycle))->assertOk()->viewData('page')['props'];

        $this->assertSame(['signed' => 1, 'total' => 2, 'unsigned_membership_ids' => [$plainM->id]], $props['classListProgress']);
        $byId = collect($props['cycle']['memberships'])->keyBy('id');
        $this->assertTrue($byId[$signedM->id]['class_list_signed']);
        $this->assertFalse($byId[$plainM->id]['class_list_signed']);
    }

    public function test_remind_notifies_only_unsigned_active_members(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);
        [$bravo] = $this->member($cycle, 'Bravo');
        [$charlie] = $this->member($cycle, 'Charlie');
        $this->member($cycle, 'Delta', false, 'withdrawn');

        $this->actingAs($this->manager())->postJson(route('alp.members.remind', $cycle))->assertOk()->assertJson(['sent' => 2]);

        $this->assertEqualsCanonicalizing([$bravo->id, $charlie->id], $this->pushed);
        Mail::assertSent(AlpClassListReminderMail::class, 2);
        Mail::assertSent(AlpClassListReminderMail::class, fn ($m) => $m->hasTo('bravo@crc.pshs.edu.ph'));
        $this->assertTrue(AlpActivityLog::where('alp_program_cycle_id', $cycle->id)->where('action', 'signature_reminder')->exists());
    }

    public function test_a_user_who_cannot_manage_the_cycle_gets_403(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha');

        $this->actingAs(User::factory()->create())->postJson(route('alp.members.remind', $cycle))->assertForbidden();

        $this->assertSame([], $this->pushed);
        Mail::assertNothingSent();
    }

    public function test_a_second_reminder_within_six_hours_is_refused_then_allowed_later(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha');
        $manager = $this->manager();

        $this->actingAs($manager)->postJson(route('alp.members.remind', $cycle))->assertOk();
        $this->actingAs($manager)->postJson(route('alp.members.remind', $cycle))->assertStatus(429);

        $this->travel(7)->hours();
        $this->actingAs($manager)->postJson(route('alp.members.remind', $cycle))->assertOk();
    }

    public function test_a_blank_school_email_skips_the_mail_and_a_push_failure_does_not_abort(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', false, 'active', ['student_email' => '']);
        [$bravo] = $this->member($cycle, 'Bravo');
        $this->mock(StudentPushService::class, fn ($m) => $m->shouldReceive('send')->andThrow(new \RuntimeException('fcm down')));

        $this->actingAs($this->manager())->postJson(route('alp.members.remind', $cycle))->assertOk()->assertJson(['sent' => 2]);

        Mail::assertSent(AlpClassListReminderMail::class, 1);
        Mail::assertSent(AlpClassListReminderMail::class, fn ($m) => $m->hasTo('bravo@crc.pshs.edu.ph'));
    }

    public function test_when_everyone_has_signed_nothing_is_sent_and_the_cooldown_is_not_spent(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);

        $this->actingAs($this->manager())->postJson(route('alp.members.remind', $cycle))->assertOk()->assertJson(['sent' => 0]);

        $this->assertFalse(Cache::has('alp-remind:'.$cycle->id));
        Mail::assertNotSent(AlpClassListReminderMail::class); // (signing itself emails a security notice)
    }
}
