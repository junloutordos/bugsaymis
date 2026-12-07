<?php

namespace Tests\Feature\Digests;

use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Database\Seeders\DigestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_digest_is_a_known_notification_category_and_not_mandatory(): void
    {
        $this->assertArrayHasKey('digest', Prefs::categories());
        $this->assertFalse(Prefs::isMandatory('digest'));
    }

    public function test_lists_every_type_with_state_and_next_send(): void
    {
        $this->seed(DigestSeeder::class);
        $user = $this->employee();

        $rows = $this->actingAs($user)->getJson(route('profile.digests'))->assertOk()->json('digests');

        $this->assertSame(['daily', 'weekly', 'monthly', 'quarterly', 'annual'], array_column($rows, 'key'));
        $byKey = array_column($rows, null, 'key');
        $this->assertFalse($byKey['daily']['subscribed']);
        $this->assertTrue($byKey['weekly']['subscribed']);
        $this->assertNull($byKey['weekly']['last_received_at']);
        $this->assertNotNull($byKey['weekly']['next_send_at']);
        $this->assertNull($byKey['annual']['next_send_at'], 'no school year defined, so no next date');
    }

    public function test_last_received_comes_from_the_latest_sent_delivery(): void
    {
        $this->seed(DigestSeeder::class);
        $user = $this->employee();
        $weekly = DigestType::where('key', 'weekly')->first();
        $edition = DigestEdition::create(['digest_type_id' => $weekly->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => 'x', 'status' => 'sent']);
        DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $user->id, 'status' => 'sent', 'sent_at' => '2026-12-07 07:01:00']);

        $rows = $this->actingAs($user)->getJson(route('profile.digests'))->json('digests');

        $this->assertStringStartsWith('2026-12-07', array_column($rows, null, 'key')['weekly']['last_received_at']);
    }

    public function test_user_toggles_subscription(): void
    {
        $this->seed(DigestSeeder::class);
        $user = $this->employee();

        $this->actingAs($user)->putJson(route('profile.digests.update'), ['subscriptions' => [
            ['key' => 'weekly', 'enabled' => false], ['key' => 'daily', 'enabled' => true],
        ]])->assertOk();

        $this->assertFalse(DigestType::where('key', 'weekly')->first()->isSubscribed($user));
        $this->assertTrue(DigestType::where('key', 'daily')->first()->isSubscribed($user));
        $this->assertSame(2, DigestSubscription::where('user_id', $user->id)->count());
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->seed(DigestSeeder::class);

        $this->actingAs($this->employee())->putJson(route('profile.digests.update'), ['subscriptions' => [['key' => 'nope', 'enabled' => true]]])
            ->assertStatus(422);
    }

    public function test_non_employee_gets_403(): void
    {
        $this->seed(DigestSeeder::class);
        $student = User::factory()->create(['account_type' => 'student', 'status' => 'active']);

        $this->actingAs($student)->getJson(route('profile.digests'))->assertForbidden();
        $this->actingAs($student)->putJson(route('profile.digests.update'), ['subscriptions' => []])->assertForbidden();
    }

    public function test_guest_is_turned_away(): void
    {
        $this->getJson(route('profile.digests'))->assertUnauthorized();
    }
}
