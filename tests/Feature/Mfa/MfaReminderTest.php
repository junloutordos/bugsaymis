<?php

namespace Tests\Feature\Mfa;

use App\Jobs\SendMfaReminders;
use App\Mail\MfaReminderMail;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MfaReminderTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function manager(): User
    {
        $role = Role::create(['name' => 'MFA Manager '.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'mfa.policy.manage'], ['module' => 'Administration', 'description' => 'x']));
        $user = $this->employee();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    private function acting(User $u): self
    {
        return $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String()]);
    }

    public function test_reminds_only_unenrolled_non_exempt_active_employees(): void
    {
        Mail::fake();
        $manager = $this->manager();
        $target = $this->employee();
        $enrolled = $this->employee(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);
        $exempt = $this->employee();
        app(MfaPolicy::class)->grantExemption($exempt, 'Waiting for a smartphone', now()->addDays(20), $manager);
        $student = User::factory()->create(['account_type' => 'student', 'status' => 'active']);
        $inactive = $this->employee(['status' => 'inactive']);

        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['all' => true])
            ->assertOk()->assertJsonPath('queued', 2); // $target and the manager (unenrolled too)

        Mail::assertSent(MfaReminderMail::class, fn ($m) => $m->hasTo($target->email));
        foreach ([$enrolled, $exempt, $student, $inactive] as $skipped) {
            Mail::assertNotSent(MfaReminderMail::class, fn ($m) => $m->hasTo($skipped->email));
        }
        $this->assertNotNull($target->fresh()->mfa_last_reminded_at);
    }

    public function test_recently_reminded_people_are_skipped_until_twenty_hours_pass(): void
    {
        Mail::fake();
        $manager = $this->manager();
        $target = $this->employee(['mfa_last_reminded_at' => now()->subHours(2)]);

        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['user_ids' => [$target->id]])
            ->assertOk()->assertJsonPath('queued', 0)->assertJsonPath('skipped', 1);
        Mail::assertNothingSent();

        $this->travel(21)->hours();
        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['user_ids' => [$target->id]])->assertOk()->assertJsonPath('queued', 1);
        Mail::assertSent(MfaReminderMail::class, 1);
    }

    public function test_selected_ids_only_and_ineligible_ids_are_ignored(): void
    {
        Mail::fake();
        $manager = $this->manager();
        $a = $this->employee();
        $b = $this->employee();
        $enrolled = $this->employee(['two_factor_confirmed_at' => now(), 'two_factor_secret' => 'JBSWY3DPEHPK3PXP']);

        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['user_ids' => [$a->id, $enrolled->id]])
            ->assertOk()->assertJsonPath('queued', 1);

        Mail::assertSent(MfaReminderMail::class, fn ($m) => $m->hasTo($a->email));
        Mail::assertNotSent(MfaReminderMail::class, fn ($m) => $m->hasTo($b->email) || $m->hasTo($enrolled->email));
    }

    public function test_a_big_send_is_split_into_chunks_of_fifty_on_the_bulk_queue(): void
    {
        Queue::fake();
        $manager = $this->manager();
        User::factory()->count(119)->create(['account_type' => 'employee', 'status' => 'active']);

        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['all' => true])->assertOk()->assertJsonPath('queued', 120);

        Queue::assertPushed(SendMfaReminders::class, 3);
        Queue::assertPushedOn('bulk', SendMfaReminders::class);
    }

    public function test_the_batch_is_audited_with_a_count(): void
    {
        Mail::fake();
        $manager = $this->manager();
        $this->employee();

        $this->acting($manager)->postJson(route('admin.mfa.remind'), ['all' => true])->assertOk();

        $row = AuditLog::where('action', 'mfa.reminder_sent')->first();
        $this->assertNotNull($row);
        $this->assertSame(2, $row->new_values['queued']);
    }

    public function test_needs_the_manage_permission(): void
    {
        $this->acting($this->employee())->postJson(route('admin.mfa.remind'), ['all' => true])->assertForbidden();
    }

    public function test_requires_ids_or_all(): void
    {
        $this->acting($this->manager())->postJson(route('admin.mfa.remind'), [])->assertStatus(422);
    }

    public function test_mail_names_the_date_and_links_without_any_secret(): void
    {
        app(MfaPolicy::class)->setEnforceAt(now()->addDays(10)->setTime(8, 0), User::factory()->create());
        $user = $this->employee(['name' => 'Ana Reyes']);

        $html = (new MfaReminderMail($user))->render();

        $this->assertStringContainsString('Ana Reyes', $html);
        $this->assertStringContainsString(now()->addDays(10)->format('F j, Y'), $html);
        $this->assertStringContainsString(route('mfa.guide'), $html);
        $this->assertStringContainsString(route('mfa.setup'), $html);
        $this->assertStringNotContainsStringIgnoringCase('secret', $html);
    }

    public function test_mail_without_a_date_does_not_invent_one(): void
    {
        $html = (new MfaReminderMail($this->employee()))->render();

        $this->assertStringNotContainsString('becomes required on', $html);
        $this->assertStringContainsString(route('mfa.setup'), $html);
    }
}
