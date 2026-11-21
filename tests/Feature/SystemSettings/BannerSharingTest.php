<?php

namespace Tests\Feature\SystemSettings;

use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BannerSharingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    /** Write raw rows (as the store would) and drop every cached copy so the next request sees them. */
    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            SystemSetting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => explode('.', $key)[0]]);
        }
        Cache::flush();
        $this->app->forgetInstance(SystemSettings::class);
    }

    private function page(): \Illuminate\Testing\TestResponse
    {
        $user = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $this->actingAs($user->fresh())
            ->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->get('/admin/settings')->assertOk();
    }

    public function test_banner_shared_when_active(): void
    {
        $this->settings(['banner.text' => 'Server upgrade tonight.', 'banner.level' => 'warning', 'banner.expires_at' => now()->addHour()->toIso8601String()]);

        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', ['text' => 'Server upgrade tonight.', 'level' => 'warning']));
    }

    public function test_banner_hidden_when_expired(): void
    {
        $this->settings(['banner.text' => 'Old news.', 'banner.expires_at' => now()->subMinute()->toIso8601String()]);

        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', null));
    }

    public function test_banner_hidden_when_empty(): void
    {
        $this->settings(['banner.text' => '   ']);
        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', null));

        $this->settings(['banner.text' => null]);
        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', null));
    }

    public function test_banner_shared_with_null_expiry(): void
    {
        $this->settings(['banner.text' => 'No end date.', 'banner.expires_at' => null]);

        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner.text', 'No end date.')->where('systemBanner.level', 'info'));
    }

    public function test_banner_level_passthrough(): void
    {
        foreach (['info', 'warning', 'critical'] as $level) {
            $this->settings(['banner.text' => 'Level test.', 'banner.level' => $level]);
            $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner.level', $level));
        }
    }

    public function test_corrupt_banner_expiry_hides_banner_and_does_not_throw(): void
    {
        // Written straight to the table, bypassing set() validation (phpMyAdmin / tinker hand-edit).
        $this->settings(['banner.text' => 'Should be hidden.', 'banner.expires_at' => 'not-a-date']);

        $this->page()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', null));
    }

    /** Guests share the same path in share(), so the login page can carry the announcement too. */
    public function test_guest_gets_banner_prop(): void
    {
        $this->settings(['banner.text' => 'Maintenance at 8pm.', 'banner.level' => 'critical']);

        $this->get('/login')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', ['text' => 'Maintenance at 8pm.', 'level' => 'critical']));
    }

    public function test_guest_gets_null_when_no_banner(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('systemBanner', null));
    }
}
