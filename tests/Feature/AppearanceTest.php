<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\Appearance;
use Database\Seeders\ImpersonationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AppearanceTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);

        return $user;
    }

    private function put_mode(string $mode)
    {
        return $this->putJson(route('profile.appearance.update'), ['mode' => $mode]);
    }

    public function test_employee_saves_a_mode(): void
    {
        $user = $this->userWithRole('Staff');

        $this->actingAs($user);
        $this->put_mode('dark')->assertOk()->assertJson(['mode' => 'dark']);

        $this->assertSame('dark', $user->fresh()->appearance);
    }

    public function test_unknown_mode_is_refused(): void
    {
        $user = $this->userWithRole('Staff');

        $this->actingAs($user);
        $this->put_mode('sepia')->assertStatus(422);

        $this->assertNull($user->fresh()->appearance);
    }

    public function test_guest_and_student_account_cannot_save(): void
    {
        $this->put_mode('dark')->assertUnauthorized();

        $student = $this->userWithRole('Student', ['account_type' => 'student']);
        $this->actingAs($student);
        $this->put_mode('dark')->assertForbidden();

        $this->assertNull($student->fresh()->appearance);
    }

    public function test_view_as_cannot_save_and_shows_light(): void
    {
        $this->withoutVite();
        $this->seed(ImpersonationPermissionSeeder::class);
        $admin = $this->userWithRole('Administrator');
        $target = $this->userWithRole('Staff');
        $target->forceFill(['appearance' => 'dark'])->save();

        $this->actingAs($admin)
            ->postJson(route('impersonate.start'), ['user_id' => $target->id, 'reason' => 'ERR-0199 repro'])
            ->assertOk();

        $this->put_mode('light')->assertForbidden();
        $this->assertSame('dark', $target->fresh()->appearance);

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('appearance.available', false)
            ->where('appearance.mode', 'light'));
    }

    public function test_first_paint_carries_the_class(): void
    {
        $this->withoutVite();
        $user = $this->userWithRole('Staff');

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('<html lang="en" class="">', false)
            ->assertDontSee('prefers-color-scheme', false);

        $user->forceFill(['appearance' => 'dark'])->save();
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertSee('<html lang="en" class="dark">', false);

        $user->forceFill(['appearance' => 'system'])->save();
        $this->actingAs($user->fresh())->get(route('dashboard'))
            ->assertSee('<html lang="en" class="">', false)
            ->assertSee('prefers-color-scheme: dark', false);
    }

    public function test_excluded_pages(): void
    {
        foreach (['Auth/Login', 'HR/Leave/PrintForm', 'StudentPortal/Signature', 'Health/Statistics/Index'] as $component) {
            $this->assertTrue(Appearance::excludes($component), $component);
        }
        foreach (['Dashboard', 'HR/Leave/Index'] as $component) {
            $this->assertFalse(Appearance::excludes($component), $component);
        }
    }
}
