<?php

namespace Tests\Feature\Atlas\LiveAccess;

use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Atlas\LiveAccess\ArrayPresenceStore;
use App\Services\Atlas\LiveAccess\PresenceRecorder;
use App\Services\Atlas\LiveAccess\PresenceStore;
use App\Services\Atlas\LiveAccess\RedisPresenceStore;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Mfa\MfaPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PresenceRecorderTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['subject', 'user_id', 'audience', 'device', 'os', 'browser', 'place_key', 'place_label', 'country', 'lat', 'lon', 'campus', 'module_key', 'module_name', 'app', 'at'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Route::middleware('web')->group(function () {
            Route::get('/_presence/page', fn () => 'ok')->name('hr.leave.presence-test');
            Route::get('/_presence/boom', fn () => abort(500))->name('hr.leave.presence-boom');
            Route::get('/_presence/student', fn () => 'ok')->name('student-portal.presence-test');
        });
        $this->collect(true);
    }

    private function collect(bool $on): void
    {
        SystemSetting::updateOrCreate(['key' => 'watchtower.live_access_collect'], ['value' => $on, 'group' => 'atlas']);
        Cache::flush();
    }

    private function staff(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    private function as(User $u): self
    {
        return $this->actingAs($u)->withSession(['mfa_verified_at' => now()->toIso8601String()]);
    }

    /** @return array<string,array> */
    private function entries(): array
    {
        return app(PresenceStore::class)->since(0);
    }

    /** A request as the recorder sees it after the response, with the given session data. */
    private function request(?User $user, array $session, string $routeName = 'hr.leave.presence-test'): Request
    {
        $request = Request::create('/_presence/page', 'GET', [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36']);
        $store = app('session')->driver();
        $store->flush();
        $store->put($session);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);
        $route = (new RoutingRoute('GET', '/_presence/page', []))->name($routeName);
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    public function test_nothing_is_recorded_while_collection_is_off(): void
    {
        $this->collect(false);

        $this->as($this->staff())->get('/_presence/page')->assertOk();

        $this->assertSame([], $this->entries());
    }

    public function test_staff_page_visit_is_recorded_without_ip_or_user_agent(): void
    {
        $user = $this->staff();

        $this->as($user)->get('/_presence/page', ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) Version/18.0 Safari/604.1'])->assertOk();

        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $entry = array_values($entries)[0];
        $this->assertEqualsCanonicalizing(self::KEYS, array_keys($entry));
        $this->assertSame('u:'.$user->id, $entry['subject']);
        $this->assertSame($user->id, $entry['user_id']);
        $this->assertSame('staff', $entry['audience']);
        $this->assertSame('phone', $entry['device']);
        $this->assertSame('web', $entry['app']);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($entry));
        $this->assertStringNotContainsString('Mozilla', json_encode($entry));
    }

    public function test_polling_and_error_requests_do_not_record(): void
    {
        $user = $this->staff();

        $this->as($user)->getJson('/_presence/page')->assertOk();
        $this->as($user)->get('/_presence/page', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->as($user)->get('/_presence/boom')->assertStatus(500);

        $this->assertSame([], $this->entries());
    }

    public function test_student_portal_session_is_recorded_as_student(): void
    {
        $this->withSession(['student_pisaysystemID' => '13-2026-001'])->get('/_presence/student')->assertOk();

        $entry = array_values($this->entries())[0];
        $this->assertSame('s:13-2026-001', $entry['subject']);
        $this->assertSame('student', $entry['audience']);
        $this->assertNull($entry['user_id']);
    }

    public function test_non_employee_web_accounts_carry_no_user_id(): void
    {
        $role = Role::firstOrCreate(['name' => 'Parent']);
        $parent = User::factory()->create(['account_type' => 'parent', 'status' => 'active']);
        $parent->roles()->attach($role);

        app(PresenceRecorder::class)->record($this->request($parent->fresh(), []), new Response('ok'));

        $entry = array_values($this->entries())[0];
        $this->assertSame('parent', $entry['audience']);
        $this->assertNull($entry['user_id']);
    }

    public function test_view_as_records_the_real_administrator(): void
    {
        $admin = $this->staff();
        $target = $this->staff();

        // Employee view-as: the signed-in user is the target.
        app(PresenceRecorder::class)->record($this->request($target, [ImpersonationService::KEY_IMPERSONATOR => $admin->id]), new Response('ok'));
        $this->assertSame(['u:'.$admin->id], array_column($this->entries(), 'subject'));

        app()->forgetInstance(PresenceStore::class);
        // Student view-as: no signed-in student user, only the student session.
        app(PresenceRecorder::class)->record($this->request($admin, [ImpersonationService::KEY_STUDENT_IMPERSONATOR => $admin->id, 'student_pisaysystemID' => '13-2026-001'], 'student-portal.presence-test'), new Response('ok'));
        $this->assertSame(['u:'.$admin->id], array_column($this->entries(), 'subject'));

        app()->forgetInstance(PresenceStore::class);
        // Acting-as substitution.
        app(PresenceRecorder::class)->record($this->request($target, ['true_user_id' => $admin->id]), new Response('ok'));
        $this->assertSame(['u:'.$admin->id], array_column($this->entries(), 'subject'));
    }

    public function test_logout_removes_the_entry(): void
    {
        // A browser sends the same session cookie on each request; the test client only does when told to.
        $this->withCookie(config('session.cookie'), \Illuminate\Support\Str::random(40));

        $this->as($this->staff())->get('/_presence/page')->assertOk();
        $this->assertCount(1, $this->entries());
        $this->post(route('logout'));
        $this->assertSame([], $this->entries());

        $this->withSession(['student_pisaysystemID' => '13-2026-001'])->get('/_presence/student')->assertOk();
        $this->assertCount(1, $this->entries());
        $this->post(route('student-portal.logout'));
        $this->assertSame([], $this->entries());
    }

    public function test_a_sign_in_still_waiting_for_two_step_is_not_recorded(): void
    {
        $this->mock(MfaPolicy::class, function ($m) {
            $m->shouldReceive('mustChallenge')->andReturn(true);
            $m->shouldReceive('mustEnroll')->andReturn(false);
            $m->shouldReceive('mustRegisterPasskey')->andReturn(false);
        });
        $user = $this->staff();

        app(PresenceRecorder::class)->record($this->request($user, [], 'mfa.challenge'), new Response('ok'));
        $this->assertSame([], $this->entries());

        app(PresenceRecorder::class)->record($this->request($user, ['mfa_verified_at' => now()->toIso8601String()]), new Response('ok'));
        $this->assertCount(1, $this->entries());
    }

    public function test_a_new_session_id_keeps_one_entry_and_sign_out_removes_it(): void
    {
        $user = $this->staff();
        $request = $this->request($user, []);
        app(PresenceRecorder::class)->record($request, new Response('ok'));
        $request->session()->regenerate(); // two-step check, view-as start and sign-in all do this
        app(PresenceRecorder::class)->record($request, new Response('ok'));
        $this->assertCount(1, $this->entries());

        $request->session()->regenerate();
        app(PresenceRecorder::class)->forget($request);
        $this->assertSame([], $this->entries());
    }

    public function test_page_still_loads_when_the_store_throws(): void
    {
        $this->app->instance(PresenceStore::class, new class implements PresenceStore
        {
            public function put(string $member, array $entry): void
            {
                throw new \RuntimeException('redis down');
            }

            public function forget(string $member): void
            {
                throw new \RuntimeException('redis down');
            }

            public function since(int $timestamp): array
            {
                throw new \RuntimeException('redis down');
            }
        });

        $this->as($this->staff())->get('/_presence/page')->assertOk();
        $this->post(route('logout'))->assertRedirect();
    }

    public function test_array_store_drops_entries_older_than_30_minutes(): void
    {
        $store = new ArrayPresenceStore;
        $store->put('old', ['at' => now()->subMinutes(31)->timestamp]);
        $store->put('new', ['at' => now()->timestamp]);

        $this->assertSame(['new'], array_keys($store->since(0)));
    }

    public function test_redis_store_skips_members_whose_entry_expired(): void
    {
        Redis::shouldReceive('zremrangebyscore')->once();
        Redis::shouldReceive('zrangebyscore')->once()->andReturn(['a', 'b']);
        Redis::shouldReceive('mget')->once()->andReturn([json_encode(['at' => 5]), null]);

        $this->assertSame(['a' => ['at' => 5]], (new RedisPresenceStore)->since(0));
    }

    public function test_command_toggles_each_setting(): void
    {
        foreach (['collect' => 'watchtower.live_access_collect', 'tab' => 'watchtower.live_access'] as $feature => $key) {
            $this->artisan("atlas:live-access {$feature} off")->assertSuccessful();
            $this->assertFalse(SystemSetting::find($key)->value);
            $this->artisan("atlas:live-access {$feature} on")->assertSuccessful();
            $this->assertTrue(SystemSetting::find($key)->value);
        }
        $this->artisan('atlas:live-access nope on')->assertFailed();
        $this->artisan('atlas:live-access tab maybe')->assertFailed();
    }
}
