<?php

namespace Tests\Feature\Suspension;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserSuspendedStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_not_suspended_by_default(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        $this->assertFalse($user->isSuspended());
    }

    public function test_suspended_with_null_until_is_suspended(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['suspended_at' => now(), 'suspended_until' => null])->save();

        $this->assertTrue($user->fresh()->isSuspended());
    }

    public function test_suspended_until_future_is_suspended(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['suspended_at' => now(), 'suspended_until' => now()->addDay()])->save();

        $this->assertTrue($user->fresh()->isSuspended());
    }

    public function test_suspended_until_past_is_not_suspended(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->forceFill(['suspended_at' => now()->subDays(2), 'suspended_until' => now()->subDay()])->save();

        $this->assertFalse($user->fresh()->isSuspended());
    }
}
