<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PasswordLoginRemovedTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_login_is_gone(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret-pass')]);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-pass'])
            ->assertStatus(405);

        $this->assertGuest();
    }

    public function test_password_reset_routes_are_gone(): void
    {
        $this->get('/forgot-password')->assertNotFound();
        $this->post('/forgot-password', ['email' => 'a@crc.pshs.edu.ph'])->assertStatus(404);
        $this->get('/reset-password/abc')->assertNotFound();
        $this->post('/reset-password', [])->assertStatus(404);
    }

    public function test_dyna_password_login_is_gone(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret-pass')]);

        $this->postJson('/api/dyna/login', [
            'email' => $user->email,
            'password' => 'secret-pass',
            'device_name' => 'Mac',
        ])->assertStatus(404);
    }

    public function test_get_login_page_still_renders(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_dyna_google_login_and_logout_routes_still_registered(): void
    {
        $this->assertTrue(Route::has('dyna.login.google'));
        $this->assertTrue(Route::has('logout'));
        $this->assertFalse(Route::has('dyna.login'));
        $this->assertFalse(Route::has('password.email'));
    }
}
