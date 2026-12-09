<?php

namespace Tests\Feature\Digests;

use App\Jobs\SendDigestEmail;
use App\Mail\DigestMail;
use App\Models\AuditLog;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Digest\Blocks\DigestBlock;
use App\Services\Digest\DigestDispatcher;
use App\Services\Digest\DigestPeriod;
use App\Services\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StudioFakeBlock implements DigestBlock
{
    public function key(): string { return 'approvals'; }
    public function label(): string { return 'Waiting for your action'; }
    public function view(): string { return 'emails.digest.blocks.approvals'; }
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        return ['count' => 2, 'items' => [['title' => 'Leave applications', 'meta' => '2 waiting', 'url' => 'https://x.test/i']], 'cta_url' => 'https://x.test/i'];
    }
}

class StudioTest extends TestCase
{
    use RefreshDatabase;

    private DigestType $weekly;

    protected function setUp(): void
    {
        parent::setUp();
        config(['digests.blocks' => ['approvals' => StudioFakeBlock::class], 'digests.owner_email' => 'owner@example.test']);
        $this->weekly = DigestType::create(['key' => 'weekly', 'name' => 'Weekly roundup', 'cadence' => 'weekly', 'blocks' => ['approvals'], 'rollout_mode' => 'everyone', 'default_on' => true]);
    }

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->load('roles');
    }

    private function viewer(): User
    {
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $role = Role::firstOrCreate(['name' => 'NewsletterViewer']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'newsletter.view'], ['module' => 'Newsletter']));
        $u->roles()->attach($role);

        return $u->load('roles');
    }

    private function staff(): User
    {
        return User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
    }

    public function test_requires_permission(): void
    {
        $nobody = $this->staff();

        $this->actingAs($nobody)->get(route('newsletter.index'))->assertForbidden();
        $this->actingAs($nobody)->putJson(route('newsletter.types.update', $this->weekly), [])->assertForbidden();
        $this->actingAs($nobody)->postJson(route('newsletter.pause'), ['paused' => true])->assertForbidden();
    }

    public function test_index_lists_types_blocks_and_editions(): void
    {
        $edition = DigestEdition::create(['digest_type_id' => $this->weekly->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => '30 Nov – 6 Dec 2026', 'status' => 'sent', 'sent_count' => 4]);

        $this->actingAs($this->admin())->get(route('newsletter.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Administration/Newsletter/Index')
                ->has('types', 1)->where('types.0.key', 'weekly')
                ->has('blockCatalog', 1)->where('blockCatalog.0.key', 'approvals')
                ->has('editions', 1)->where('editions.0.id', $edition->id)
                ->where('paused', false)->where('canManage', true));
    }

    public function test_viewer_can_read_but_not_change(): void
    {
        $viewer = $this->viewer();

        $this->actingAs($viewer)->get(route('newsletter.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('canManage', false));
        $this->actingAs($viewer)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => false, 'rollout_mode' => 'everyone', 'blocks' => ['approvals']])->assertForbidden();
    }

    public function test_update_type_validates_block_keys(): void
    {
        $admin = $this->admin();
        Role::firstOrCreate(['name' => 'DivisionChief']);

        $this->actingAs($admin)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => true, 'rollout_mode' => 'everyone', 'blocks' => ['approvals', 'made_up']])
            ->assertStatus(422)->assertJsonValidationErrors('blocks.1');
        $this->actingAs($admin)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => true, 'rollout_mode' => 'sometimes', 'blocks' => ['approvals']])
            ->assertStatus(422)->assertJsonValidationErrors('rollout_mode');

        $this->actingAs($admin)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => false, 'rollout_mode' => 'owner_only', 'blocks' => ['approvals'], 'audience_roles' => ['DivisionChief']])
            ->assertOk();

        $t = $this->weekly->fresh();
        $this->assertFalse($t->enabled);
        $this->assertSame('owner_only', $t->rollout_mode);
        $this->assertSame(['DivisionChief'], $t->audience_roles);
        $this->assertTrue(AuditLog::where('action', 'digest.type_updated')->exists());
    }

    public function test_the_studio_can_subscribe_everyone_by_default_and_an_old_client_leaves_it_alone(): void
    {
        $admin = $this->admin();
        $this->weekly->update(['default_on' => false, 'rollout_mode' => 'everyone']);

        $this->actingAs($admin)->get(route('newsletter.index'))
            ->assertInertia(fn (Assert $p) => $p->where('types.0.default_on', false));

        // A client that predates the toggle does not send it: the stored value must not change.
        $this->actingAs($admin)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => true, 'rollout_mode' => 'everyone', 'blocks' => ['approvals'], 'audience_roles' => []])->assertOk();
        $this->assertFalse($this->weekly->fresh()->default_on);

        $this->actingAs($admin)->putJson(route('newsletter.types.update', $this->weekly), ['enabled' => true, 'rollout_mode' => 'everyone', 'blocks' => ['approvals'], 'audience_roles' => [], 'default_on' => true])->assertOk();
        $this->assertTrue($this->weekly->fresh()->default_on);

        $log = AuditLog::where('action', 'digest.type_updated')->latest('id')->first();
        $this->assertFalse($log->old_values['default_on']);
        $this->assertTrue($log->new_values['default_on']);
    }

    public function test_preview_as_is_audited_and_matches_recipient_content(): void
    {
        $recipient = $this->staff();

        $res = $this->actingAs($this->admin())->postJson(route('newsletter.preview', $this->weekly), ['user_id' => $recipient->id])->assertOk();

        $this->assertStringContainsString('Leave applications', $res->json('html'));
        $this->assertStringContainsString('Your weekly digest', $res->json('subject'));
        $this->assertTrue(AuditLog::where('action', 'digest.preview_as')->exists());
    }

    public function test_preview_reports_empty_when_the_person_has_nothing(): void
    {
        config(['digests.blocks' => []]);

        $this->actingAs($this->admin())->postJson(route('newsletter.preview', $this->weekly), ['user_id' => $this->staff()->id])
            ->assertOk()->assertJson(['empty' => true, 'html' => null]);
    }

    public function test_test_send_goes_only_to_admin(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->staff();

        $this->actingAs($admin)->postJson(route('newsletter.test', $this->weekly))->assertOk();

        Mail::assertSent(DigestMail::class, 1);
        Mail::assertSent(DigestMail::class, fn ($m) => $m->hasTo($admin->email));
        $this->assertTrue(AuditLog::where('action', 'digest.test_sent')->exists());
    }

    public function test_pause_stops_dispatch(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $this->staff();

        $this->actingAs($admin)->postJson(route('newsletter.pause'), ['paused' => true])->assertOk()->assertJson(['paused' => true]);

        $this->assertTrue((bool) app(SystemSettings::class)->get('digests.paused'));
        $this->assertSame([], app(DigestDispatcher::class)->dispatchDue(CarbonImmutable::parse('2026-12-07 07:00', 'Asia/Manila')));
        Queue::assertNothingPushed();

        $this->actingAs($admin)->postJson(route('newsletter.pause'), ['paused' => false])->assertOk();
        $this->assertCount(1, app(DigestDispatcher::class)->dispatchDue(CarbonImmutable::parse('2026-12-07 07:00', 'Asia/Manila')));
    }

    public function test_upcoming_draft_keeps_its_editors_note_through_dispatch(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $this->staff();
        $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00', 'Asia/Manila')->toDateTime());

        $this->actingAs($admin)->postJson(route('newsletter.upcoming', $this->weekly))->assertOk();
        $this->actingAs($admin)->postJson(route('newsletter.upcoming', $this->weekly))->assertOk(); // second click reuses it

        $edition = DigestEdition::sole();
        $this->assertSame('draft', $edition->status);
        $this->assertSame('2026-12-07', $edition->period_start->toDateString());
        $this->assertSame('2026-12-13', $edition->period_end->toDateString());

        $this->actingAs($admin)->putJson(route('newsletter.editions.update', $edition), ['editors_note' => 'Welcome back, everyone!'])->assertOk();

        $sent = app(DigestDispatcher::class)->dispatchDue(CarbonImmutable::parse('2026-12-14 07:00', 'Asia/Manila'));

        $this->assertSame($edition->id, $sent[0]->id);
        $this->assertSame('Welcome back, everyone!', $edition->fresh()->editors_note);
        $this->assertSame('sending', $edition->fresh()->status);
        $this->assertSame(1, DigestEdition::count());
    }

    public function test_editors_note_editable_only_before_dispatch(): void
    {
        $sent = DigestEdition::create(['digest_type_id' => $this->weekly->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => 'x', 'status' => 'sent', 'dispatched_at' => now()]);

        $this->actingAs($this->admin())->putJson(route('newsletter.editions.update', $sent), ['editors_note' => 'too late'])->assertStatus(422);

        $this->assertNull($sent->fresh()->editors_note);
    }

    public function test_edition_page_lists_deliveries_and_resend_requeues_failed(): void
    {
        Queue::fake();
        $edition = DigestEdition::create(['digest_type_id' => $this->weekly->id, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'label' => 'x', 'status' => 'sent', 'dispatched_at' => now()]);
        $ok = $this->staff();
        $bad = $this->staff();
        DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $ok->id, 'status' => 'sent']);
        DigestDelivery::create(['edition_id' => $edition->id, 'user_id' => $bad->id, 'status' => 'failed', 'error' => 'smtp down']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('newsletter.editions.show', $edition))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Administration/Newsletter/Edition')->has('deliveries', 2)->where('edition.id', $edition->id));

        $this->actingAs($admin)->post(route('newsletter.editions.resend-failed', $edition))->assertRedirect();

        Queue::assertPushed(SendDigestEmail::class, 1);
        $this->assertSame('queued', DigestDelivery::where('user_id', $bad->id)->value('status'));
    }
}
