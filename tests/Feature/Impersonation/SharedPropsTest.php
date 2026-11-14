<?php

namespace Tests\Feature\Impersonation;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Role;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class SharedPropsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ImpersonationPermissionSeeder::class);
        $this->admin = User::factory()->create(['name' => 'Ada Admin']);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $this->target = User::factory()->create(['name' => 'Maria Santos']);
        $this->target->roles()->attach(Role::firstOrCreate(['name' => 'Staff'])->id);
    }

    private function req(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => Auth::user());
        $this->app->instance('request', $request);

        return $request;
    }

    private function shared(Request $request): array
    {
        $shared = (new HandleInertiaRequests)->share($request);

        return [
            'impersonating' => value($shared['impersonating']),
            'canImpersonate' => value($shared['canImpersonate']),
        ];
    }

    public function test_nothing_is_shared_normally_and_only_the_administrator_can_impersonate(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        $shared = $this->shared($request);
        $this->assertNull($shared['impersonating']);
        $this->assertTrue($shared['canImpersonate']);

        Auth::login($this->target);
        $this->assertFalse($this->shared($request)['canImpersonate']);
    }

    public function test_banner_data_is_shared_while_impersonating(): void
    {
        $request = $this->req();
        Auth::login($this->admin);
        app(ImpersonationService::class)->start($this->admin, $this->target, 'ERR-0199 repro', $request);

        $shared = $this->shared($request);

        $this->assertSame('Maria Santos', $shared['impersonating']['name']);
        $this->assertSame(['Staff'], $shared['impersonating']['roles']);
        $this->assertSame('ERR-0199 repro', $shared['impersonating']['reason']);
        $this->assertSame('Ada Admin', $shared['impersonating']['impersonator_name']);
        $this->assertSame('employee', $shared['impersonating']['kind']);
        $this->assertNotNull($shared['impersonating']['expires_at']);
        $this->assertFalse($shared['canImpersonate'], 'the launcher is hidden while viewing as someone');
    }
}
