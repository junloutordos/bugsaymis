<?php

namespace Tests\Feature\Mfa;

use App\Mail\MfaResetMail;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use App\Services\Mfa\MfaService;
use App\Services\Mfa\TrustedDeviceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaPolicyAdminTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function withPerms(array $perms): User
    {
        $role = Role::create(['name' => 'MFA Admin '.uniqid()]);
        foreach ($perms as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'Administration', 'description' => $name]));
        }
        $user = $this->employee();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    private function superAdmin(): User
    {
        $user = $this->employee();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $user->fresh();
    }

    private function roled(string $role): User
    {
        $user = $this->employee();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role]));

        return $user->fresh();
    }

    private function enroll(User $user): User
    {
        $mfa = app(MfaService::class);
        $setup = $mfa->beginEnrollment($user);
        $mfa->confirmEnrollment($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        return $user->fresh();
    }

    /** Acts as a user whose MFA is satisfied, so these tests exercise the admin routes themselves. */
    private function actingVerified(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    public function test_users_without_permission_get_403_everywhere(): void
    {
        $user = $this->employee();
        $target = $this->employee();

        $this->actingAs($user)->get(route('admin.mfa-policy.index'))->assertForbidden();
        $this->actingAs($user)->putJson(route('admin.mfa-policy.update'), ['enforce_at' => null])->assertForbidden();
        $this->actingAs($user)->postJson(route('admin.mfa-policy.exempt'), ['user_id' => $target->id, 'reason' => 'long enough reason'])->assertForbidden();
        $this->actingAs($user)->postJson(route('admin.mfa.reset'), ['user_id' => $target->id, 'reason' => 'long enough reason'])->assertForbidden();
    }

    public function test_index_shows_counts_and_state(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        $this->enroll($this->employee());
        User::factory()->create(['account_type' => 'student', 'status' => 'active']);

        $this->actingVerified($admin)->get(route('admin.mfa-policy.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('Admin/MfaPolicy')
                ->where('policy.state', 'voluntary')
                ->where('counts.employees', 2)
                ->where('counts.enrolled', 1)
                ->where('canReset', false)
                ->where('canManage', true));
    }

    public function test_update_sets_the_date_and_audits_it(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        $when = now()->addDays(14)->setTime(8, 0);

        $this->actingVerified($admin)->putJson(route('admin.mfa-policy.update'), ['enforce_at' => $when->format('Y-m-d\TH:i')])
            ->assertOk()->assertJsonPath('state', 'announced');

        $this->assertSame('announced', app(MfaPolicy::class)->state());
        $this->assertTrue(AuditLog::where('action', 'mfa.policy_updated')->exists());
    }

    public function test_a_past_date_needs_explicit_confirmation(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        $this->actingVerified($admin);
        $past = now()->subDay()->format('Y-m-d\TH:i');

        $this->putJson(route('admin.mfa-policy.update'), ['enforce_at' => $past])->assertStatus(422);
        $this->assertSame('voluntary', app(MfaPolicy::class)->state());

        $this->putJson(route('admin.mfa-policy.update'), ['enforce_at' => $past, 'confirm_immediate' => true])
            ->assertOk()->assertJsonPath('state', 'enforced');
    }

    public function test_clearing_the_date_returns_to_voluntary(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        app(MfaPolicy::class)->setEnforceAt(now()->addDays(5), $admin);

        $this->actingVerified($admin)->putJson(route('admin.mfa-policy.update'), ['enforce_at' => null])
            ->assertOk()->assertJsonPath('state', 'voluntary');
    }

    public function test_exemption_for_a_guarded_role_is_403_even_via_direct_post(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);

        foreach (['Administrator', 'HR', 'Payroll Officer', 'OCD'] as $role) {
            $target = $this->roled($role);
            $this->actingVerified($admin)->postJson(route('admin.mfa-policy.exempt'), ['user_id' => $target->id, 'reason' => 'trying to exempt a guarded role'])
                ->assertForbidden();
            $this->assertNull($target->fresh()->mfa_exempt_until);
        }
    }

    public function test_exemption_requires_a_reason_and_round_trips(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        $target = $this->employee();
        $this->actingVerified($admin);

        $this->postJson(route('admin.mfa-policy.exempt'), ['user_id' => $target->id, 'reason' => 'no'])->assertStatus(422);

        $this->postJson(route('admin.mfa-policy.exempt'), ['user_id' => $target->id, 'reason' => 'Waiting for a smartphone', 'until' => now()->addDays(30)->toDateString()])
            ->assertOk();
        $this->assertTrue(app(MfaPolicy::class)->isExempt($target->fresh()));

        $this->get(route('admin.mfa-policy.index'))
            ->assertInertia(fn (Assert $p) => $p->has('exemptions', 1)->where('exemptions.0.user.id', $target->id)->where('exemptions.0.reason', 'Waiting for a smartphone'));

        $this->deleteJson(route('admin.mfa-policy.exempt.destroy', $target->id))->assertOk();
        $this->assertFalse(app(MfaPolicy::class)->isExempt($target->fresh()));
    }

    public function test_user_search_returns_only_employees_with_exemptibility_flag(): void
    {
        $admin = $this->withPerms(['mfa.policy.manage']);
        $this->employee(['name' => 'Zed Findable']);
        $guarded = $this->roled('HR');
        $guarded->update(['name' => 'Zed Guarded']);
        User::factory()->create(['name' => 'Zed Student', 'account_type' => 'student', 'status' => 'active']);

        $rows = $this->actingVerified($admin)->getJson(route('admin.mfa-policy.users', ['search' => 'Zed']))->assertOk()->json('users');

        $this->assertCount(2, $rows);
        $byName = collect($rows)->keyBy('name');
        $this->assertTrue($byName['Zed Findable']['can_exempt']);
        $this->assertFalse($byName['Zed Guarded']['can_exempt']);
    }

    public function test_reset_needs_its_own_permission_a_reason_and_an_enrolled_target(): void
    {
        $manager = $this->withPerms(['mfa.policy.manage']);
        $resetter = $this->withPerms(['users.mfa.reset']);
        $target = $this->enroll($this->employee());

        $this->actingVerified($manager)->postJson(route('admin.mfa.reset'), ['user_id' => $target->id, 'reason' => 'Lost the phone at the airport'])->assertForbidden();

        $this->actingVerified($resetter);
        $this->postJson(route('admin.mfa.reset'), ['user_id' => $target->id, 'reason' => 'short'])->assertStatus(422);
        $this->postJson(route('admin.mfa.reset'), ['user_id' => $this->employee()->id, 'reason' => 'This person never enrolled'])->assertStatus(422);
        $this->assertTrue($target->fresh()->hasMfaEnabled());
    }

    public function test_reset_clears_mfa_devices_and_tokens_notifies_and_audits(): void
    {
        Mail::fake();
        $resetter = $this->withPerms(['users.mfa.reset']);
        $target = $this->enroll($this->employee());
        app(TrustedDeviceService::class)->trust($target, Request::create('/'));
        $target->createToken('Dyna on Mac', ['dyna']);

        $this->actingVerified($resetter)->postJson(route('admin.mfa.reset'), ['user_id' => $target->id, 'reason' => 'Lost the phone at the airport'])
            ->assertOk();

        $fresh = $target->fresh();
        $this->assertFalse($fresh->hasMfaEnabled());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertDatabaseCount('mfa_trusted_devices', 0);
        Mail::assertSent(MfaResetMail::class, fn ($m) => $m->hasTo($target->email));

        $row = AuditLog::where('action', 'mfa.admin_reset')->first();
        $this->assertNotNull($row);
        $this->assertSame($resetter->id, $row->user_id);
        $this->assertSame($target->id, (int) $row->auditable_id);
        $this->assertStringContainsString('Lost the phone', json_encode($row->new_values));
    }

    public function test_after_a_reset_the_user_must_enrol_again_when_enforced(): void
    {
        Mail::fake();
        $resetter = $this->enroll($this->withPerms(['users.mfa.reset']));
        $target = $this->enroll($this->employee());
        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), $resetter);

        $this->actingVerified($resetter)->postJson(route('admin.mfa.reset'), ['user_id' => $target->id, 'reason' => 'New phone, old one broken'])->assertOk();

        $this->assertTrue(app(MfaPolicy::class)->mustEnroll($target->fresh()));
    }

    public function test_an_administrator_cannot_reset_their_own_mfa_through_the_ui(): void
    {
        $admin = $this->enroll($this->superAdmin());

        $this->actingVerified($admin)->postJson(route('admin.mfa.reset'), ['user_id' => $admin->id, 'reason' => 'Resetting myself to skip the code'])
            ->assertStatus(422);
        $this->assertTrue($admin->fresh()->hasMfaEnabled());
    }
}
