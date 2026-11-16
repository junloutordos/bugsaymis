<?php

namespace Tests\Feature\Mfa;

use App\Models\User;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MfaSharedPropsTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    private function enroll(User $user): User
    {
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    }

    public function test_voluntary_state(): void
    {
        $this->actingAs($this->employee())->get(route('mfa.guide'))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('Mfa/Guide')
                ->where('mfaStatus.state', 'voluntary')
                ->where('mfaStatus.enrolled', false)
                ->where('mfaStatus.exempt', false)
                ->where('mfaStatus.daysLeft', null)
                ->where('mfaStatus.enforceAt', null));
    }

    public function test_announced_state_carries_the_date_and_days_left(): void
    {
        app(MfaPolicy::class)->setEnforceAt(now()->addDays(10), User::factory()->create());

        $this->actingAs($this->employee())->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('mfaStatus.state', 'announced')
                ->where('mfaStatus.daysLeft', 10)
                ->whereNot('mfaStatus.enforceAt', null));
    }

    public function test_enrolled_and_exempt_flags(): void
    {
        $admin = User::factory()->create();
        $policy = app(MfaPolicy::class);
        $policy->setEnforceAt(now()->addDays(3), $admin);

        $enrolled = $this->enroll($this->employee());
        $this->actingAs($enrolled)->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus.enrolled', true));

        $exempt = $this->employee();
        $policy->grantExemption($exempt, 'Waiting for a smartphone', now()->addDays(20), $admin);
        $this->actingAs($exempt->fresh())->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus.exempt', true)->where('mfaStatus.enrolled', false));
    }

    public function test_students_and_parents_get_no_mfa_status(): void
    {
        $student = User::factory()->create(['account_type' => 'student', 'status' => 'active']);

        $this->actingAs($student)->get(route('mfa.guide'))
            ->assertInertia(fn (Assert $p) => $p->where('mfaStatus', null));
    }

    public function test_guide_is_readable_by_users_still_pending_mfa(): void
    {
        app(MfaPolicy::class)->setEnforceAt(now()->subMinute(), User::factory()->create());

        // Forced to enrol: not yet set up.
        $this->actingAs($this->employee())->get(route('mfa.guide'))->assertOk();

        // Enrolled but has not entered a code this session.
        $this->actingAs($this->enroll($this->employee()))->get(route('mfa.guide'))->assertOk();
    }

    public function test_guide_requires_sign_in(): void
    {
        $this->get(route('mfa.guide'))->assertRedirect(route('login'));
    }
}
