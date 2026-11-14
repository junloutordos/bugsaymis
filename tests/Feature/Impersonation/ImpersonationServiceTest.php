<?php

namespace Tests\Feature\Impersonation;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ImpersonationServiceTest extends TestCase
{
    use RefreshDatabase;

    private ImpersonationService $svc;
    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(ImpersonationService::class);

        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->target = User::factory()->create();
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        return $request;
    }

    public function test_admin_starts_and_target_becomes_current_user(): void
    {
        $request = $this->req();
        Auth::login($this->admin);

        $this->svc->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $this->assertSame($this->target->id, Auth::id());
        $this->assertSame($this->admin->id, $this->svc->impersonatorId($request));
        $this->assertTrue($this->svc->isActive($request));
        $this->assertTrue($this->svc->isImpersonatingEmployee($request));
        $this->assertNotNull($this->svc->expiresAt($request));
    }

    public function test_leave_restores_admin_and_clears_keys(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $this->svc->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $restored = $this->svc->leave($request);

        $this->assertSame($this->admin->id, $restored->id);
        $this->assertSame($this->admin->id, Auth::id());
        $this->assertFalse($this->svc->isActive($request));
        $this->assertNull($request->session()->get('impersonator_id'));
    }

    public function test_start_and_end_are_audited_against_the_admin(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $this->svc->start($this->admin, $this->target, 'ERR-0199 repro', $request);
        $this->svc->leave($request);

        $started = AuditLog::where('action', 'impersonation.started')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $started->user_id);
        $this->assertSame($this->target->id, (int) $started->new_values['target_id']);
        $this->assertSame('ERR-0199 repro', $started->new_values['reason']);
        $this->assertTrue(AuditLog::where('action', 'impersonation.ended')->where('user_id', $this->admin->id)->exists());
    }

    public function test_expired_leave_is_logged_as_expired(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $this->svc->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $this->svc->leave($request, 'expired');

        $this->assertTrue(AuditLog::where('action', 'impersonation.expired')->exists());
    }

    public function test_rules_reject_bad_targets_and_reason(): void
    {
        $request = $this->req();
        Auth::login($this->admin);

        $otherAdmin = User::factory()->create();
        $otherAdmin->roles()->attach(Role::where('name', 'Administrator')->first()->id);
        $inactive = User::factory()->create(['status' => 'inactive']);
        $student = User::factory()->create(['account_type' => 'student']);

        foreach ([$otherAdmin, $inactive, $this->admin, $student] as $bad) {
            try {
                $this->svc->start($this->admin, $bad, 'valid reason', $request);
                $this->fail('expected a ValidationException for user '.$bad->id);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('user_id', $e->errors());
            }
        }

        $this->expectException(ValidationException::class);
        $this->svc->start($this->admin, $this->target, 'abc', $request);
    }

    public function test_cannot_nest(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $this->svc->start($this->admin, $this->target, 'first reason', $request);

        $another = User::factory()->create();
        $this->expectException(ValidationException::class);
        $this->svc->start($this->admin, $another, 'second reason', $request);
    }

    public function test_non_administrator_cannot_start(): void
    {
        $request = $this->req();
        $this->expectException(HttpException::class);
        $this->svc->start($this->target, $this->admin, 'valid reason', $request);
    }

    public function test_expires_after_the_cap(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $this->svc->start($this->admin, $this->target, 'valid reason', $request);

        $this->assertFalse($this->svc->hasExpired($request));
        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertTrue($this->svc->hasExpired($request));
    }
}
