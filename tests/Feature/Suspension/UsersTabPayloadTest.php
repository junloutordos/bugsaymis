<?php

namespace Tests\Feature\Suspension;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsersTabPayloadTest extends TestCase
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

    private function rows(string $query = ''): \Illuminate\Support\Collection
    {
        $res = $this->actingAs($this->admin())
            ->withSession(['mfa_verified_at' => now()->toIso8601String(), 'mfa_fresh_at' => now()->toIso8601String()])
            ->getJson('/admin/rbac/users?per_page=100'.$query);
        $res->assertOk();

        return collect($res->json('data'))->keyBy('id');
    }

    private function suspend(User $u, $until = null, string $reason = 'Because'): void
    {
        $u->forceFill(['suspended_at' => now()->subDay(), 'suspended_until' => $until, 'suspension_reason' => $reason])->save();
    }

    public function test_payload_has_suspension_fields(): void
    {
        $plain = $this->employee();
        $rows = $this->rows();
        $this->assertArrayHasKey('is_suspended', $rows[$plain->id]);
        $this->assertArrayHasKey('suspended_until', $rows[$plain->id]);
        $this->assertArrayHasKey('suspension_reason', $rows[$plain->id]);
        $this->assertFalse($rows[$plain->id]['is_suspended']);
        $this->assertNull($rows[$plain->id]['suspended_until']);
    }

    public function test_indefinite_and_future_are_suspended_expired_is_not(): void
    {
        $indef = $this->employee(); $this->suspend($indef);
        $future = $this->employee(); $this->suspend($future, now()->addDays(3));
        $expired = $this->employee(); $this->suspend($expired, now()->subHour());

        $rows = $this->rows();
        $this->assertTrue($rows[$indef->id]['is_suspended']);
        $this->assertSame('Because', $rows[$indef->id]['suspension_reason']);
        $this->assertTrue($rows[$future->id]['is_suspended']);
        $this->assertNotNull($rows[$future->id]['suspended_until']);
        $this->assertFalse($rows[$expired->id]['is_suspended']);
    }

    public function test_suspended_filter_lists_only_currently_suspended(): void
    {
        $indef = $this->employee(); $this->suspend($indef);
        $expired = $this->employee(); $this->suspend($expired, now()->subHour());
        $plain = $this->employee();

        $rows = $this->rows('&status=suspended');
        $this->assertTrue($rows->has($indef->id));
        $this->assertFalse($rows->has($expired->id));
        $this->assertFalse($rows->has($plain->id));
    }
}
