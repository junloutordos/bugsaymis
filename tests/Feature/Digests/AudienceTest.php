<?php

namespace Tests\Feature\Digests;

use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Services\Digest\DigestAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AudienceTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $mode = 'everyone', ?array $roles = null, bool $defaultOn = true): DigestType
    {
        return DigestType::create([
            'key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals'],
            'rollout_mode' => $mode, 'audience_roles' => $roles, 'default_on' => $defaultOn,
        ]);
    }

    private function staff(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['account_type' => 'employee', 'status' => 'active'], $attrs));
    }

    public function test_owner_only_mode_returns_just_owner(): void
    {
        $owner = $this->staff(['email' => 'owner@example.test']);
        $this->staff();
        config(['digests.owner_email' => 'owner@example.test']);

        $ids = (new DigestAudience())->recipients($this->type('owner_only'))->pluck('id')->all();

        $this->assertSame([$owner->id], $ids);
    }

    public function test_everyone_mode_excludes_inactive_suspended_and_students(): void
    {
        $ok = $this->staff();
        $this->staff(['status' => 'inactive']);
        $this->staff(['suspended_at' => now()->subDay(), 'suspended_until' => null]);
        User::factory()->create(['account_type' => 'student', 'status' => 'active']);
        User::factory()->create(['account_type' => 'parent', 'status' => 'active']);

        $ids = (new DigestAudience())->recipients($this->type())->pluck('id')->all();

        $this->assertSame([$ok->id], $ids);
    }

    public function test_unsubscribed_user_excluded_and_reason_is_recorded(): void
    {
        $user = $this->staff();
        $type = $this->type();
        DigestSubscription::create(['user_id' => $user->id, 'digest_type_id' => $type->id, 'enabled' => false]);

        $this->assertSame('unsubscribed', (new DigestAudience())->classify($type, $user));
        $this->assertCount(0, (new DigestAudience())->recipients($type));
        $this->assertCount(1, (new DigestAudience())->candidates($type), 'still a candidate, so a skipped row can be logged');
    }

    public function test_default_off_type_skips_users_without_a_row(): void
    {
        $user = $this->staff();

        $this->assertSame('unsubscribed', (new DigestAudience())->classify($this->type('everyone', null, false), $user));
    }

    public function test_user_with_digest_email_switched_off_is_skipped(): void
    {
        $user = $this->staff();
        UserNotificationPreference::create(['user_id' => $user->id, 'category' => 'digest', 'in_app' => true, 'email' => false]);

        $this->assertSame('unsubscribed', (new DigestAudience())->classify($this->type(), $user));
    }

    public function test_audience_roles_filter(): void
    {
        $chief = $this->staff();
        $chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief']));
        $plain = $this->staff();
        $type = $this->type('everyone', ['DivisionChief']);

        $this->assertNull((new DigestAudience())->classify($type, $chief->load('roles')));
        $this->assertSame('not_in_audience', (new DigestAudience())->classify($type, $plain->load('roles')));
    }

    public function test_classify_reasons(): void
    {
        $a = new DigestAudience();
        $type = $this->type();

        $this->assertNull($a->classify($type, $this->staff()));
        $this->assertSame('no_email', $a->classify($type, $this->staff(['email' => ''])));
        $this->assertSame('suspended', $a->classify($type, $this->staff(['suspended_at' => now()->subDay(), 'suspended_until' => null])));
        $ownerOnly = $type->replicate();
        $ownerOnly->rollout_mode = 'owner_only';
        $this->assertSame('owner_only', $a->classify($ownerOnly, $this->staff()));
    }
}
