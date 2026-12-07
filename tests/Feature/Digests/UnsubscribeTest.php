<?php

namespace Tests\Feature\Digests;

use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use App\Services\Digest\DigestPeriod;
use App\Services\Digest\DigestUnsubscribeLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UnsubscribeFakeBlock implements DigestBlock
{
    public function key(): string { return 'approvals'; }
    public function label(): string { return 'Waiting for your action'; }
    public function view(): string { return 'emails.digest.blocks.approvals'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        return ['count' => 1, 'items' => [['title' => 'Leave applications', 'meta' => '1 waiting', 'url' => 'https://x.test/i']], 'cta_url' => 'https://x.test/i'];
    }
}

class UnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $key = 'weekly'): DigestType
    {
        return DigestType::create(['key' => $key, 'name' => ucfirst($key).' roundup', 'cadence' => $key, 'blocks' => ['approvals'], 'default_on' => true]);
    }

    public function test_valid_link_unsubscribes_without_login(): void
    {
        $user = User::factory()->create();
        $type = $this->type();
        $url = (new DigestUnsubscribeLinks())->unsubscribeUrl($user, $type);

        $this->postJson($url, [])->assertOk()->assertJson(['subscribed' => false]);

        $this->assertFalse(DigestSubscription::where(['user_id' => $user->id, 'digest_type_id' => $type->id])->value('enabled'));
    }

    public function test_one_click_form_post_from_a_mail_client_works(): void
    {
        $user = User::factory()->create();
        $type = $this->type();
        $url = (new DigestUnsubscribeLinks())->unsubscribeUrl($user, $type);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertFalse($type->fresh()->isSubscribed($user));
    }

    public function test_show_page_lists_state(): void
    {
        $user = User::factory()->create();
        $type = $this->type();

        $this->get((new DigestUnsubscribeLinks())->unsubscribeUrl($user, $type))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Digest/Unsubscribe')
                ->where('typeName', 'Weekly roundup')->where('subscribed', true));
    }

    public function test_tampered_signature_is_403_and_changes_nothing(): void
    {
        $user = User::factory()->create();
        $type = $this->type();
        $url = (new DigestUnsubscribeLinks())->unsubscribeUrl($user, $type);
        $tampered = preg_replace('/signature=[0-9a-f]+/', 'signature=deadbeef', $url);

        $this->get($tampered)->assertForbidden();
        $this->postJson($tampered, [])->assertForbidden();
        $this->assertSame(0, DigestSubscription::count());
    }

    public function test_link_for_another_user_cannot_be_reused(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $type = $this->type();
        $url = (new DigestUnsubscribeLinks())->unsubscribeUrl($a, $type);

        $this->postJson(str_replace("/{$a->id}/", "/{$b->id}/", $url), [])->assertForbidden();
        $this->assertTrue($type->fresh()->isSubscribed($b));
    }

    public function test_expired_link_is_403(): void
    {
        $user = User::factory()->create();
        $type = $this->type();
        $expired = URL::temporarySignedRoute('digest.unsubscribe.show', now()->subMinute(), ['user' => $user->id, 'type' => $type->id]);

        $this->postJson($expired, [])->assertForbidden();
        $this->assertTrue($type->fresh()->isSubscribed($user));
    }

    public function test_unsubscribe_all_covers_every_type_and_resubscribe_restores(): void
    {
        $user = User::factory()->create();
        $weekly = $this->type('weekly');
        $monthly = $this->type('monthly');
        $url = (new DigestUnsubscribeLinks())->unsubscribeUrl($user, $weekly);

        $this->postJson($url, ['action' => 'unsubscribe_all'])->assertOk();
        $this->assertFalse($weekly->fresh()->isSubscribed($user));
        $this->assertFalse($monthly->fresh()->isSubscribed($user));

        $this->postJson($url, ['action' => 'resubscribe'])->assertOk()->assertJson(['subscribed' => true]);
        $this->assertTrue($weekly->fresh()->isSubscribed($user));
        $this->assertFalse($monthly->fresh()->isSubscribed($user), 'resubscribe only restores the digest in the link');
    }

    public function test_view_in_browser_shows_the_same_digest(): void
    {
        config(['digests.blocks' => ['approvals' => UnsubscribeFakeBlock::class]]);
        $user = User::factory()->create(['name' => 'Maria Santos']);
        $type = $this->type();
        $edition = DigestEdition::create(['digest_type_id' => $type->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => '30 Nov – 6 Dec 2026', 'status' => 'sent']);
        $delivery = DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $user->id, 'status' => 'sent']);

        $this->get((new DigestUnsubscribeLinks())->browserUrl($delivery))
            ->assertOk()
            ->assertSee('Leave applications')
            ->assertSee('Maria');
    }

    public function test_view_in_browser_needs_a_valid_signature(): void
    {
        $this->get('/digest/view/1')->assertForbidden();
    }
}
