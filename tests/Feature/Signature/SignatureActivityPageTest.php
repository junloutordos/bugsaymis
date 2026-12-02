<?php

namespace Tests\Feature\Signature;

use App\Models\DigitalSignature;
use App\Models\Role;
use App\Models\SignatureEvent;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SignatureActivityPageTest extends TestCase
{
    use RefreshDatabase;

    private function event(User $u, array $o = []): SignatureEvent
    {
        return SignatureEvent::create($o + ['user_id' => $u->id, 'module' => 'Gate Pass', 'method' => 'pin', 'document_title' => 'GP-1', 'occurred_at' => now()]);
    }

    private function admin(): User
    {
        $a = User::factory()->create();
        $a->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        return $a;
    }

    public function test_people_see_only_their_own_events(): void
    {
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->event($me);
        $this->event($other);

        $this->actingAs($me)->get(route('signature.activity', ['user_id' => $other->id, 'q' => 'GP']))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Signature/Activity')->has('events.data', 1)->where('isOwn', true)->has('people', 0));
        $this->actingAs($me)->get(route('signature.activity.user', $other))->assertForbidden();
        $this->actingAs($me)->get(route('signature.activity.user.export', $other))->assertForbidden();
    }

    public function test_administrator_view_is_audited(): void
    {
        $other = User::factory()->create();
        $this->event($other);

        $this->actingAs($this->admin())->get(route('signature.activity.user', $other))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('events.data', 1)->where('isOwn', false));
        $this->assertDatabaseHas('audit_logs', ['action' => 'signature.activity.viewed', 'auditable_id' => $other->id]);
    }

    public function test_filters_apply_to_page_and_export_and_formulas_are_neutralised(): void
    {
        $me = User::factory()->create();
        $this->event($me, ['document_title' => '=HYPERLINK("x")', 'module' => 'Leave Application']);
        $this->event($me);

        $this->actingAs($me)->get(route('signature.activity', ['module' => 'Leave Application']))
            ->assertInertia(fn (Assert $p) => $p->has('events.data', 1));
        $csv = $this->actingAs($me)->get(route('signature.activity.export', ['module' => 'Leave Application']))->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('GP-1', $csv);
    }

    public function test_lock_affects_only_the_signed_in_person(): void
    {
        [$me, $other] = [User::factory()->create(), User::factory()->create()];
        $this->actingAs($me)->post(route('signature.activity.lock'), ['user_id' => $other->id]);

        $this->assertNotNull($me->fresh()->signature_locked_at);
        $this->assertNull($other->fresh()->signature_locked_at);
    }

    public function test_backfill_copies_history_once(): void
    {
        $u = User::factory()->create();
        app(DigitalSignatureService::class)->signHistorical($u, 'App\\Models\\GatePass', 7, 'Old GP', 'x', ['backfilled' => true], now()->subYear());
        $this->assertSame(0, SignatureEvent::count());

        $this->artisan('signature:backfill-events', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, SignatureEvent::count());
        $this->artisan('signature:backfill-events')->assertSuccessful();
        $this->artisan('signature:backfill-events')->assertSuccessful();

        $e = SignatureEvent::sole();
        $this->assertSame(['not_recorded', 'Gate Pass', DigitalSignature::sole()->id], [$e->method, $e->module, $e->digital_signature_id]);
        $this->assertTrue($e->occurred_at->isSameDay(now()->subYear()));
    }
}
