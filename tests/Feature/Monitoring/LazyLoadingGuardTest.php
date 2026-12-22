<?php

namespace Tests\Feature\Monitoring;

use App\Models\Role;
use App\Models\User;
use App\Support\LazyLoadingGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class LazyLoadingGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'Filer']);
        User::factory()->count(3)->create()->each(fn (User $u) => $u->roles()->attach($role));
        Cache::flush();
        LazyLoadingGuard::forget();
    }

    public function test_an_n_plus_one_is_logged_once_and_the_relation_still_loads(): void
    {
        $log = Log::spy();

        foreach (User::all() as $user) {
            $this->assertNotNull($user->roles);
        }
        LazyLoadingGuard::forget(); // a later request: still quiet for the rest of the day
        foreach (User::all() as $user) {
            $user->roles;
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Lazy loading (N+1)'
            && $context['model'] === User::class && $context['relation'] === 'roles'
            && str_starts_with((string) $context['where'], 'tests/Feature/Monitoring/LazyLoadingGuardTest.php:'));
    }

    public function test_eager_loading_and_single_models_are_quiet(): void
    {
        $log = Log::spy();

        foreach (User::with('roles')->get() as $user) {
            $user->roles;
        }
        User::first()->roles; // one model, one query: not an N+1

        $log->shouldNotHaveReceived('warning');
    }
}
