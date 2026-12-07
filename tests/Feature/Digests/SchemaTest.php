<?php

namespace Tests\Feature\Digests;

use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use Database\Seeders\DigestSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $key = 'weekly', bool $defaultOn = true): DigestType
    {
        return DigestType::create([
            'key' => $key, 'name' => ucfirst($key).' digest', 'cadence' => $key,
            'blocks' => ['approvals'], 'default_on' => $defaultOn,
        ]);
    }

    public function test_migration_creates_tables_and_unique_keys(): void
    {
        $type = $this->type();
        $attrs = ['digest_type_id' => $type->id, 'period_start' => '2026-12-01', 'period_end' => '2026-12-07',
            'label' => '1–7 Dec', 'status' => 'scheduled'];
        $edition = DigestEdition::create($attrs);

        try {
            DigestEdition::create($attrs);
            $this->fail('duplicate (type, period_start) edition was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Duplicate', $e->getMessage());
        }

        $user = User::factory()->create();
        DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $user->id, 'status' => 'queued']);

        $this->expectException(QueryException::class);
        DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $user->id, 'status' => 'queued']);
    }

    public function test_is_subscribed_uses_default_when_no_row(): void
    {
        $user = User::factory()->create();
        $weekly = $this->type('weekly', true);
        $daily = $this->type('daily', false);

        $this->assertTrue($weekly->isSubscribed($user));
        $this->assertFalse($daily->isSubscribed($user));

        DigestSubscription::create(['user_id' => $user->id, 'digest_type_id' => $weekly->id, 'enabled' => false]);
        DigestSubscription::create(['user_id' => $user->id, 'digest_type_id' => $daily->id, 'enabled' => true]);

        $this->assertFalse($weekly->fresh()->isSubscribed($user));
        $this->assertTrue($daily->fresh()->isSubscribed($user));
    }

    public function test_seeder_creates_the_five_types_with_owner_only_rollout(): void
    {
        $this->seed(DigestSeeder::class);

        $this->assertSame(['annual', 'daily', 'monthly', 'quarterly', 'weekly'],
            DigestType::orderBy('key')->pluck('key')->all());
        $this->assertSame(0, DigestType::where('rollout_mode', '!=', 'owner_only')->count());
        $this->assertFalse(DigestType::where('key', 'daily')->first()->default_on);
        $this->assertTrue(DigestType::where('key', 'weekly')->first()->default_on);
    }
}
