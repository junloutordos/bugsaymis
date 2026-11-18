<?php

namespace Tests\Feature\Notices;

use App\Jobs\NotifyAnnouncementJob;
use App\Jobs\SendAnnouncementEmail;
use App\Mail\AnnouncementMail;
use App\Models\Administration\Announcement;
use App\Models\Role;
use App\Models\StudentAttendance\ParentContact;
use App\Models\StudentCredential;
use App\Models\User;
use App\Services\AnnouncementDelivery;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AnnouncementEmailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $admin->roles()->attach(Role::create(['name' => 'Administrator'])->id);

        return $admin;
    }

    private function draft(string $audience, User $by): Announcement
    {
        return Announcement::create([
            'title' => 'Test Notice', 'body' => 'Body text', 'audience' => $audience,
            'status' => 'draft', 'created_by' => $by->id,
        ]);
    }

    private function student(string $sysId, ?string $email): int
    {
        $id = DB::table('students')->insertGetId([
            'pisaysystemID' => $sysId, 'firstname' => 'Stu', 'lastname' => $sysId, 'student_email' => $email,
        ]);
        StudentCredential::create([
            'student_id' => $id, 'email' => "{$sysId}@example.com", 'password' => bcrypt('x'),
            'status' => 'active', 'email_verified_at' => now(),
        ]);

        return $id;
    }

    public function test_publishing_all_snapshots_staff_students_and_parents_with_skip_reasons(): void
    {
        Queue::fake();
        $admin = $this->admin();
        User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'staff@example.com']);
        $this->student('S1', 'stu1@example.com');
        $this->student('S2', null);
        ParentContact::create(['name' => 'P On', 'email' => 'p-on@example.com', 'password' => bcrypt('x'), 'status' => 'active', 'notify_email' => true]);
        ParentContact::create(['name' => 'P Off', 'email' => 'p-off@example.com', 'password' => bcrypt('x'), 'status' => 'active', 'notify_email' => false]);

        $a = $this->draft('all', $admin);
        $this->actingAs($admin)->post(route('announcements.publish', $a->id))->assertRedirect();

        $this->assertSame(1, $a->recipients()->where('recipient_type', 'student')->where('email', 'stu1@example.com')->count());
        $this->assertSame(2, $a->recipients()->where('recipient_type', 'student')->count());
        $this->assertSame(2, $a->recipients()->where('recipient_type', 'parent')->count());
        $this->assertTrue($a->recipients()->where('recipient_type', 'staff')->where('email', 'staff@example.com')->exists());
        Queue::assertPushed(NotifyAnnouncementJob::class);
    }

    public function test_audience_group_only_snapshots_that_group(): void
    {
        $admin = $this->admin();
        $this->student('S1', 'stu1@example.com');
        ParentContact::create(['name' => 'P', 'email' => 'p@example.com', 'password' => bcrypt('x'), 'status' => 'active']);

        $a = $this->draft('parents', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);
        app(AnnouncementDelivery::class)->snapshot($a);

        $this->assertSame(['parent'], $a->recipients()->pluck('recipient_type')->unique()->values()->all());
    }

    public function test_job_queues_one_email_per_recipient_and_delivery_marks_status(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->student('S1', 'stu1@example.com');
        $this->student('S2', null);
        $a = $this->draft('students', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);

        Queue::fake([SendAnnouncementEmail::class]);
        (new NotifyAnnouncementJob($a->id))->handle(app(\App\Services\NoticeAudienceResolver::class), $this->mock(FcmService::class)->shouldIgnoreMissing());
        Queue::assertPushed(SendAnnouncementEmail::class, 2);

        foreach ($a->recipients as $r) {
            (new SendAnnouncementEmail($a->id, $r->id))->handle(app(AnnouncementDelivery::class));
        }

        Mail::assertSent(AnnouncementMail::class, 1);
        $this->assertSame(1, $a->recipients()->where('email_status', 'sent')->count());
        $skipped = $a->recipients()->where('email_status', 'skipped')->first();
        $this->assertStringContainsString('No email', $skipped->email_error);
    }

    public function test_retry_does_not_double_send_but_forced_resend_does(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->student('S1', 'stu1@example.com');
        $a = $this->draft('students', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);
        app(AnnouncementDelivery::class)->snapshot($a);
        $r = $a->recipients()->first();

        (new SendAnnouncementEmail($a->id, $r->id))->handle(app(AnnouncementDelivery::class));
        (new SendAnnouncementEmail($a->id, $r->id))->handle(app(AnnouncementDelivery::class));
        Mail::assertSent(AnnouncementMail::class, 1);

        (new SendAnnouncementEmail($a->id, $r->id, true))->handle(app(AnnouncementDelivery::class));
        Mail::assertSent(AnnouncementMail::class, 2);
    }

    public function test_staff_who_opted_out_of_announcement_emails_are_skipped(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $staff = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'email' => 'opt@example.com']);
        \App\Models\UserNotificationPreference::create(['user_id' => $staff->id, 'category' => 'announcements', 'in_app' => true, 'email' => false]);
        $a = $this->draft('employees', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);
        app(AnnouncementDelivery::class)->snapshot($a);
        $r = $a->recipients()->where('user_id', $staff->id)->first();

        (new SendAnnouncementEmail($a->id, $r->id))->handle(app(AnnouncementDelivery::class));

        $this->assertSame('skipped', $r->fresh()->email_status);
        $this->assertStringContainsString('Opted out', $r->fresh()->email_error);
    }

    public function test_show_page_gives_managers_counts_and_hides_recipients_from_readers(): void
    {
        $admin = $this->admin();
        $reader = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $a = $this->draft('employees', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);
        app(AnnouncementDelivery::class)->snapshot($a);

        $this->actingAs($admin)->get(route('announcements.show', $a->id))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Administration/Announcements/Show')
                ->where('canManage', true)->where('stats.total', 2));

        $this->actingAs($reader)->get(route('announcements.show', $a->id))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('canManage', false)->where('stats', null)->where('recipients', []));
    }

    public function test_reader_cannot_open_a_draft_or_someone_elses_specific_announcement(): void
    {
        $admin = $this->admin();
        $reader = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $draft = $this->draft('all', $admin);
        $this->actingAs($reader)->get(route('announcements.show', $draft->id))->assertNotFound();

        $specific = $this->draft('specific', $admin);
        $specific->update(['status' => 'published', 'published_at' => now()]);
        $this->actingAs($reader)->get(route('announcements.show', $specific->id))->assertNotFound();
    }

    public function test_resend_bulk_only_unsent_requeues_pending_and_failed(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $a = $this->draft('employees', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);
        app(AnnouncementDelivery::class)->snapshot($a);
        $a->recipients()->update(['email_status' => 'sent']);
        $a->recipients()->first()->update(['email_status' => 'failed']);

        $this->actingAs($admin)->post(route('announcements.recipients.resendBulk', $a->id), ['only_unsent' => true])->assertRedirect();

        Queue::assertPushed(SendAnnouncementEmail::class, 1);
    }

    public function test_non_managers_cannot_resend(): void
    {
        $admin = $this->admin();
        $reader = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $a = $this->draft('employees', $admin);
        $a->update(['status' => 'published', 'published_at' => now()]);

        $this->actingAs($reader)->post(route('announcements.recipients.resendBulk', $a->id), [])->assertForbidden();
    }
}
