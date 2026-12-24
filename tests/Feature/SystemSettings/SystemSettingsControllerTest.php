<?php

namespace Tests\Feature\SystemSettings;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SystemSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $user->fresh();
    }

    private function act(User $user): self
    {
        return $this->actingAs($user)->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()]);
    }

    private function admin(): User
    {
        return $this->userWithRole('Administrator');
    }

    public function test_admin_sees_settings_page(): void
    {
        $this->act($this->admin())->get('/admin/settings')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Settings/Index')
                ->where('canManage', true)
                ->has('groups', 5)
                ->where('groups.0.key', 'maintenance')
                ->where('groups.1.key', 'banner')
                ->where('groups.2.key', 'holiday')
                ->where('groups.3.key', 'security')
                ->where('groups.4.key', 'notifications')
                ->has('groups.0.settings', 6)
                ->has('groups.0.settings.0', fn ($s) => $s->where('key', 'maintenance.enabled')->where('label', 'Maintenance mode enabled')
                    ->where('type', 'bool')->where('value', false)->where('default', false))
                ->where('groups.1.settings.1.options', ['info', 'warning', 'critical'])
                ->missing('groups.0.settings.0.rules'));
    }

    public function test_page_reflects_saved_value_and_route_names(): void
    {
        $admin = $this->admin();
        app(SystemSettings::class)->set('banner.text', 'Hello', $admin);

        $this->assertSame(url('/admin/settings'), route('admin.settings'));
        $this->assertSame(url('/admin/settings/banner'), route('admin.settings.update', 'banner'));
        $this->act($admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('groups.1.settings.0.value', 'Hello'));
    }

    public function test_non_admin_forbidden(): void
    {
        $user = $this->userWithRole('Staff');
        $this->act($user)->get('/admin/settings')->assertForbidden();
        $this->act($user)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true])->assertForbidden();
        $this->assertNull(SystemSetting::where('key', 'maintenance.enabled')->first());
    }

    public function test_guest_redirected(): void
    {
        $this->get('/admin/settings')->assertRedirect();
        $this->putJson('/admin/settings/maintenance', [])->assertUnauthorized();
    }

    public function test_update_maintenance_group_saves_and_audits(): void
    {
        $admin = $this->admin();

        $this->act($admin)->putJson('/admin/settings/maintenance', [
            'maintenance.enabled' => true,
            'maintenance.message' => 'Back at noon.',
            'maintenance.bypass_ips' => ['10.0.0.0/24'],
        ])->assertOk()->assertJson(['message' => 'Settings saved.']);

        $s = app(SystemSettings::class);
        $this->assertTrue($s->get('maintenance.enabled'));
        $this->assertSame('Back at noon.', $s->get('maintenance.message'));
        $this->assertSame(['10.0.0.0/24'], $s->get('maintenance.bypass_ips'));
        $this->assertSame(3, AuditLog::where('action', 'system_setting.updated')->where('user_id', $admin->id)->count());
    }

    public function test_json_update_returns_fresh_group_payload(): void
    {
        $res = $this->act($this->admin())->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true, 'maintenance.message' => 'Back soon.'])
            ->assertOk()
            ->assertJson(['message' => 'Settings saved.', 'group' => ['key' => 'maintenance', 'label' => 'Maintenance']]);

        $byKey = collect($res->json('group.settings'))->keyBy('key');
        $this->assertCount(6, $byKey);
        $this->assertTrue($byKey['maintenance.enabled']['value']);
        $this->assertSame('Back soon.', $byKey['maintenance.message']['value']);
        $this->assertSame('bool', $byKey['maintenance.enabled']['type']);
        $this->assertArrayNotHasKey('rules', $byKey['maintenance.enabled']);

        // Same shape index() builds for that group.
        $this->act($this->admin())->get('/admin/settings')->assertInertia(fn (AssertableInertia $p) => $p->where('groups.0', $res->json('group')));
    }

    public function test_maintenance_payload_carries_bypass_user_names(): void
    {
        $admin = $this->admin();
        $a = User::factory()->create(['name' => 'Ana Reyes']);
        $b = User::factory()->create(['name' => 'Ben Cruz']);

        $res = $this->act($admin)->putJson('/admin/settings/maintenance', ['maintenance.bypass_user_ids' => [$b->id, $a->id]])->assertOk();
        $this->assertSame([['id' => $a->id, 'name' => 'Ana Reyes'], ['id' => $b->id, 'name' => 'Ben Cruz']], $res->json('group.bypass_users'));

        $this->act($admin)->get('/admin/settings')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('groups.0.bypass_users', $res->json('group.bypass_users'))
            ->missing('groups.1.bypass_users'));

        $res = $this->act($admin)->putJson('/admin/settings/maintenance', ['maintenance.bypass_user_ids' => []])->assertOk();
        $this->assertSame([], $res->json('group.bypass_users'));
    }

    public function test_save_is_immediately_visible_after_cache_warm(): void
    {
        $admin = $this->admin();
        $s = app(SystemSettings::class);
        $this->assertFalse($s->get('maintenance.enabled')); // warms memo + cache

        $this->act($admin)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true])->assertOk();

        $this->assertTrue($s->get('maintenance.enabled'));
        $this->app->forgetInstance(SystemSettings::class);
        $this->assertTrue(app(SystemSettings::class)->get('maintenance.enabled'));
    }

    public function test_omitted_keys_left_unchanged(): void
    {
        $admin = $this->admin();
        $s = app(SystemSettings::class);
        $s->set('maintenance.message', 'Keep me', $admin);

        $this->act($admin)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true])->assertOk();

        $this->assertSame('Keep me', $s->get('maintenance.message'));
    }

    public function test_inertia_update_redirects_back_with_success(): void
    {
        $this->act($this->admin())->from('/admin/settings')->put('/admin/settings/banner', ['banner.text' => 'Hi', 'banner.level' => 'warning'])
            ->assertRedirect('/admin/settings')->assertSessionHas('success');
        $this->assertSame('warning', app(SystemSettings::class)->get('banner.level'));
    }

    public function test_unknown_group_404(): void
    {
        $this->act($this->admin())->putJson('/admin/settings/nope', ['a' => 1])->assertNotFound();
    }

    public function test_invalid_payload_422_and_nothing_saved(): void
    {
        $admin = $this->admin();
        $s = app(SystemSettings::class);
        $this->assertSame('info', $s->get('banner.level')); // warm cache/memo

        // One valid key, one invalid key: neither may persist.
        $this->act($admin)->putJson('/admin/settings/banner', ['banner.text' => 'Valid text', 'banner.level' => 'bogus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['banner.level'])
            ->assertJsonMissingValidationErrors(['banner.text']);

        $this->assertSame(0, SystemSetting::count());
        $this->assertSame(0, AuditLog::where('action', 'system_setting.updated')->count());
        $this->assertNull($s->get('banner.text'));
        $this->assertSame('info', $s->get('banner.level'));
        $this->app->forgetInstance(SystemSettings::class);
        $this->assertNull(app(SystemSettings::class)->get('banner.text'));
    }

    public function test_invalid_item_error_keyed_by_setting_key(): void
    {
        $this->act($this->admin())->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true, 'maintenance.bypass_ips' => ['not-an-ip']])
            ->assertStatus(422)->assertJsonValidationErrors(['maintenance.bypass_ips']);
        $this->assertSame(0, SystemSetting::count());
    }

    public function test_rolled_back_save_leaves_no_stale_cache(): void
    {
        $admin = $this->admin();
        $s = app(SystemSettings::class);

        try {
            $s->setMany(['banner.text' => 'Ghost', 'banner.level' => 'bogus'], $admin, 'banner');
            $this->fail('expected ValidationException');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        $this->assertNull($s->get('banner.text'));
        $this->assertArrayNotHasKey('banner.text', (array) Cache::get('system_settings.group.banner', []));
    }

    public function test_unknown_key_in_group_rejected(): void
    {
        $this->act($this->admin())->putJson('/admin/settings/banner', ['banner.text' => 'x', 'maintenance.enabled' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['maintenance.enabled']);
        $this->act($this->admin())->putJson('/admin/settings/banner', ['banner.bogus' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['banner.bogus']);
        $this->assertSame(0, SystemSetting::count());
    }

    public function test_settings_stub_route_redirects(): void
    {
        $this->assertSame(url('/settings'), route('settings'));
        $this->act($this->admin())->get('/settings')->assertRedirect('/admin/settings');
    }

    public function test_settings_routes_reachable_while_maintenance_on(): void
    {
        $admin = $this->admin();
        $this->act($admin)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => true])->assertOk();

        // Even a different admin (not on the bypass list) can still reach the exempt paths.
        $other = $this->admin();
        $this->act($other)->get('/admin/settings')->assertOk();
        $this->act($other)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => false])->assertOk();
        $this->assertFalse(app(SystemSettings::class)->get('maintenance.enabled'));

        // Non-admins hit the role gate (403), not the maintenance 503.
        app(SystemSettings::class)->set('maintenance.enabled', true, $admin);
        $staff = $this->userWithRole('Staff');
        $this->act($staff)->get('/admin/settings')->assertForbidden();
        $this->act($staff)->putJson('/admin/settings/maintenance', ['maintenance.enabled' => false])->assertForbidden();
    }

    public function test_put_route_requires_fresh_mfa_middleware(): void
    {
        $route = Route::getRoutes()->getByName('admin.settings.update');
        $this->assertContains('mfa.fresh', $route->gatherMiddleware());
        $this->assertContains('role:Administrator', $route->gatherMiddleware());
        $this->assertNotContains('mfa.fresh', Route::getRoutes()->getByName('admin.settings')->gatherMiddleware());
    }
}
