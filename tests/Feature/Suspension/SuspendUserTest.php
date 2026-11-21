<?php

namespace Tests\Feature\Suspension;

use App\Mail\AccountSuspendedMail;
use App\Mail\AccountUnsuspendedMail;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SuspendUserTest extends TestCase
{
    use RefreshDatabase;

    private function employee(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    private function admin(): User
    {
        $user = $this->employee();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $user->fresh();
    }

    private function act(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    public function test_admin_can_suspend_with_reason(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->admin(); // a second active admin exists
        $target = $this->employee();

        $this->act($admin)->post(route('admin.users.suspend', $target), ['reason' => 'Investigation'])
            ->assertRedirect()->assertSessionHas('success');

        $target->refresh();
        $this->assertTrue($target->isSuspended());
        $this->assertSame('Investigation', $target->suspension_reason);
        $this->assertSame($admin->id, (int) $target->suspended_by);
        $this->assertNull($target->suspended_until);
    }

    public function test_reason_required(): void
    {
        $target = $this->employee();
        $this->act($this->admin())->post(route('admin.users.suspend', $target), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertFalse($target->fresh()->isSuspended());
    }

    public function test_until_must_be_future(): void
    {
        $target = $this->employee();
        $this->act($this->admin())->post(route('admin.users.suspend', $target), ['reason' => 'x', 'until' => now()->subDay()->toDateTimeString()])
            ->assertSessionHasErrors('until');
        $this->assertFalse($target->fresh()->isSuspended());
    }

    public function test_cannot_suspend_self(): void
    {
        $admin = $this->admin();
        $this->admin();
        $this->act($admin)->post(route('admin.users.suspend', $admin), ['reason' => 'x'])
            ->assertSessionHasErrors();
        $this->assertFalse($admin->fresh()->isSuspended());
    }

    public function test_cannot_suspend_last_active_admin(): void
    {
        $actor = $this->admin();
        $last = $this->admin();
        // The acting admin is no longer an active admin (in-memory user still authenticates), so $last is the only one left.
        User::whereKey($actor->id)->update(['status' => 'inactive']);

        $this->act($actor)->post(route('admin.users.suspend', $last), ['reason' => 'x'])
            ->assertSessionHasErrors();
        $this->assertFalse($last->fresh()->isSuspended());
    }

    public function test_non_admin_forbidden(): void
    {
        $target = $this->employee();
        $this->act($this->employee())->post(route('admin.users.suspend', $target), ['reason' => 'x'])
            ->assertForbidden();
        $this->assertFalse($target->fresh()->isSuspended());
    }

    public function test_suspend_deletes_target_sessions_and_tokens(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->admin();
        $target = $this->employee();
        $other = $this->employee();
        $target->createToken('t');
        $other->createToken('t');
        foreach ([$target, $other] as $u) {
            DB::table('sessions')->insert(['id' => 'sess-'.$u->id, 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->act($admin)->post(route('admin.users.suspend', $target), ['reason' => 'x'])->assertRedirect();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
        $this->assertSame(0, $target->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_suspend_writes_audit_and_queues_mail(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->admin();
        $target = $this->employee();

        $this->act($admin)->post(route('admin.users.suspend', $target), ['reason' => 'Policy breach'])->assertRedirect();

        $log = AuditLog::where('action', 'user.suspended')->where('auditable_id', $target->id)->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Policy breach', json_encode($log->new_values));
        Mail::assertQueued(AccountSuspendedMail::class, fn ($m) => $m->hasTo($target->email));
    }

    public function test_unsuspend_clears_columns_and_audits(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $target = $this->employee();
        $target->forceFill(['suspended_at' => now(), 'suspended_by' => $admin->id, 'suspension_reason' => 'x'])->save();

        $this->act($admin)->post(route('admin.users.unsuspend', $target))->assertRedirect();

        $target->refresh();
        $this->assertFalse($target->isSuspended());
        $this->assertNull($target->suspended_at);
        $this->assertNull($target->suspended_until);
        $this->assertNull($target->suspended_by);
        $this->assertNull($target->suspension_reason);
        $this->assertNotNull(AuditLog::where('action', 'user.unsuspended')->where('auditable_id', $target->id)->first());
        Mail::assertQueued(AccountUnsuspendedMail::class);
    }
}
