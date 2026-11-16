<?php

namespace Tests\Feature\Mfa;

use App\Models\AuditLog;
use App\Models\MfaPolicyRow;
use App\Models\Role;
use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MfaPolicyTest extends TestCase
{
    use RefreshDatabase;

    private MfaPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = app(MfaPolicy::class);
    }

    private function userWithRole(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role]));

        return $user->fresh();
    }

    private function enroll(User $user): User
    {
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    public function test_no_date_is_voluntary(): void
    {
        $this->assertSame('voluntary', $this->policy->state());
        $this->assertNull($this->policy->daysUntilEnforcement());
    }

    public function test_future_date_is_announced_and_past_is_enforced(): void
    {
        $admin = User::factory()->create();

        $this->policy->setEnforceAt(now()->addDays(10), $admin);
        $this->assertSame('announced', $this->policy->state());
        $this->assertSame(10, $this->policy->daysUntilEnforcement());

        $this->policy->setEnforceAt(now()->subMinute(), $admin);
        $this->assertSame('enforced', $this->policy->state());
        $this->assertSame(0, $this->policy->daysUntilEnforcement());
    }

    public function test_moving_the_date_forward_returns_to_announced_and_clears_cutover(): void
    {
        $admin = User::factory()->create();
        $this->policy->setEnforceAt(now()->subDay(), $admin);
        MfaPolicyRow::current()->update(['cutover_at' => now()]);

        $this->policy->setEnforceAt(now()->addDays(5), $admin);

        $this->assertSame('announced', $this->policy->state());
        $this->assertNull(MfaPolicyRow::current()->cutover_at);
    }

    public function test_clearing_the_date_returns_to_voluntary(): void
    {
        $admin = User::factory()->create();
        $this->policy->setEnforceAt(now()->subDay(), $admin);

        $this->policy->setEnforceAt(null, $admin);

        $this->assertSame('voluntary', $this->policy->state());
    }

    public function test_changing_the_policy_is_audited(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        $this->policy->setEnforceAt(now()->addDays(3), $admin);

        $this->assertTrue(AuditLog::where('action', 'mfa.policy_updated')->exists());
    }

    public function test_must_enroll_only_when_enforced_and_unenrolled(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);
        $admin = User::factory()->create();

        $this->assertFalse($this->policy->mustEnroll($user));

        $this->policy->setEnforceAt(now()->addDays(2), $admin);
        $this->assertFalse($this->policy->mustEnroll($user));

        $this->policy->setEnforceAt(now()->subMinute(), $admin);
        $this->assertTrue($this->policy->mustEnroll($user));
        $this->assertFalse($this->policy->mustEnroll($this->enroll($user)));
    }

    public function test_exempt_user_is_not_forced(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['account_type' => 'employee']);
        $this->policy->setEnforceAt(now()->subMinute(), $admin);

        $this->policy->grantExemption($user, 'Has no smartphone yet', now()->addDays(30), $admin);

        $this->assertTrue($this->policy->isExempt($user->fresh()));
        $this->assertFalse($this->policy->mustEnroll($user->fresh()));
    }

    public function test_exempt_and_enrolled_is_still_challenged(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['account_type' => 'employee']);
        $this->policy->grantExemption($user, 'Temporary until phone arrives', now()->addDays(30), $admin);

        $this->assertFalse($this->policy->mustChallenge($user->fresh()));
        $this->assertTrue($this->policy->mustChallenge($this->enroll($user->fresh())));
    }

    public function test_exemption_expires(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['account_type' => 'employee']);
        $this->policy->setEnforceAt(now()->subMinute(), $admin);
        $this->policy->grantExemption($user, 'Short exemption for testing', now()->addDays(2), $admin);

        $this->travel(3)->days();

        $this->assertFalse($this->policy->isExempt($user->fresh()));
        $this->assertTrue($this->policy->mustEnroll($user->fresh()));
    }

    public function test_exemption_defaults_to_ninety_days(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['account_type' => 'employee']);

        $this->policy->grantExemption($user, 'Default window please', null, $admin);

        $this->assertSame(now()->addDays(90)->toDateString(), $user->fresh()->mfa_exempt_until->toDateString());
        $this->assertSame($admin->id, $user->fresh()->mfa_exempt_by);
    }

    public function test_exemption_requires_a_real_reason(): void
    {
        $admin = User::factory()->create();
        $user = User::factory()->create(['account_type' => 'employee']);

        $this->expectException(ValidationException::class);
        $this->policy->grantExemption($user, 'no', null, $admin);
    }

    public function test_guarded_roles_cannot_be_exempted(): void
    {
        $admin = User::factory()->create();

        foreach (['Administrator', 'HR', 'Payroll Officer', 'OCD'] as $role) {
            $target = $this->userWithRole($role, ['account_type' => 'employee']);
            $this->assertFalse($this->policy->canBeExempted($target), "$role should be guarded");

            try {
                $this->policy->grantExemption($target, 'Trying to exempt a guarded role', null, $admin);
                $this->fail("$role was exempted");
            } catch (AuthorizationException) {
                $this->assertNull($target->fresh()->mfa_exempt_until);
            }
        }
    }

    public function test_ordinary_roles_can_be_exempted(): void
    {
        $this->assertTrue($this->policy->canBeExempted($this->userWithRole('Faculty', ['account_type' => 'employee'])));
    }

    public function test_revoke_exemption_clears_fields_and_audits(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $user = User::factory()->create(['account_type' => 'employee']);
        $this->policy->grantExemption($user, 'Reason long enough', null, $admin);

        $this->policy->revokeExemption($user->fresh(), $admin);

        $fresh = $user->fresh();
        $this->assertNull($fresh->mfa_exempt_until);
        $this->assertNull($fresh->mfa_exempt_reason);
        $this->assertTrue(AuditLog::where('action', 'mfa.exemption_revoked')->exists());
    }

    public function test_students_and_parents_never_must_enroll_or_challenge(): void
    {
        $admin = User::factory()->create();
        $this->policy->setEnforceAt(now()->subMinute(), $admin);

        $student = User::factory()->create(['account_type' => 'student']);
        $parentByRole = $this->userWithRole('Parent', ['account_type' => null]);

        foreach ([$student, $parentByRole] as $u) {
            $this->assertFalse($this->policy->mustEnroll($u));
            $this->assertFalse($this->policy->mustChallenge($u));
        }
    }

    public function test_is_employee_account_mirrors_the_employees_scope(): void
    {
        $this->assertTrue(User::factory()->create(['account_type' => 'employee'])->isEmployeeAccount());
        $this->assertFalse(User::factory()->create(['account_type' => 'student'])->isEmployeeAccount());
        $this->assertTrue($this->userWithRole('Faculty', ['account_type' => null])->isEmployeeAccount());
        $this->assertFalse($this->userWithRole('Student', ['account_type' => null])->isEmployeeAccount());
    }
}
