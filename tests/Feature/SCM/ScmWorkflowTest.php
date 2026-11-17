<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmCompleteness;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmWorkflowTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private User $coordinator;

    private User $admin;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->makeScmClassRecord('Math 1', [$this->sid => 45]);                        // low grade → needs a narrative

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        $this->readyToSign($this->adviser);
        $this->readyToSign($this->coordinator);
        $this->admin = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock']);
        $this->packet = $this->makeScmPacket();
    }

    private function complete(): void
    {
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'low_grade', 'subject_key' => 'MATH 1', 'fields' => ['reasons' => 'x']]);
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'smct_gwa', 'subject_key' => '', 'fields' => ['problem' => 'x']]);
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'anecdotal', 'subject_key' => '', 'fields' => ['narrative' => 'x']]);
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $t) {
            for ($i = 1; $i <= 7; $i++) {
                ScmCharacterRating::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'trait' => $t, 'indicator' => $i, 'rating' => 'VG']);
            }
        }
    }

    public function test_completeness_lists_missing_narratives_and_ratings(): void
    {
        $c = ScmCompleteness::for(app(ScmPacketService::class)->viewModel($this->packet));

        $this->assertSame(3, $c['narratives']);                                           // low-grade report, SMCT/GWA summary, anecdotal report
        $this->assertSame(1, $c['ratings']);
        $this->assertContains('Character rating — ALPHA, Al X.', $c['items']);
    }

    public function test_students_without_grades_are_reported_as_incomplete(): void
    {
        $nograde = $this->makeScmStudent('NOGRADE', 'Nia', 'F');
        $this->enrollScm($nograde);                                                       // no class-record row at all

        $c = ScmCompleteness::for(app(ScmPacketService::class)->viewModel($this->packet));

        $this->assertSame(1, $c['grades']);
        $this->assertContains('Grades — NOGRADE, Nia X.', $c['items']);
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['pin' => '123456'])
            ->assertStatus(422)->assertJsonFragment(['Grades — NOGRADE, Nia X.']);
    }

    public function test_submit_is_blocked_while_incomplete_unless_acknowledged(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['pin' => '123456'])
            ->assertStatus(422)->assertJsonStructure(['message', 'missing']);
        $this->assertSame('draft', $this->packet->fresh()->status);

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true, 'pin' => '123456'])->assertOk();
        $this->assertSame('submitted', $this->packet->fresh()->status);
    }

    public function test_complete_packet_submits_without_acknowledgement(): void
    {
        $this->complete();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['pin' => '123456'])->assertOk();
        $this->assertSame(0, ScmCompleteness::for(app(ScmPacketService::class)->viewModel($this->packet->fresh()))['narratives']);
    }

    public function test_return_to_draft_keeps_narratives_and_ratings_and_notifies_the_adviser(): void
    {
        $this->complete();
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['pin' => '123456'])->assertOk();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.return', $this->packet), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.return', $this->packet), [])->assertStatus(422);              // reason required
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.return', $this->packet), ['reason' => 'Fix the grade narrative'])->assertOk();

        $fresh = $this->packet->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->snapshot);
        $this->assertSame(3, ScmNarrative::count());
        $this->assertSame(49, ScmCharacterRating::count());
        $this->assertSame(1, \DB::table('notifications')->where('notifiable_id', $this->adviser->id)->count());
    }

    public function test_unlock_needs_the_unlock_permission_and_a_reason_and_is_audited(): void
    {
        $this->packet->update(['status' => 'locked', 'locked_by' => $this->admin->id, 'locked_at' => now()]);

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.unlock', $this->packet), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->postJson(route('scm.packets.unlock', $this->packet), [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(route('scm.packets.unlock', $this->packet), ['reason' => 'Wrong subject group'])->assertOk();

        $this->assertSame('draft', $this->packet->fresh()->status);
        $log = AuditLog::where('action', 'scm.packet.unlock')->first();
        $this->assertSame('Wrong subject group', $log->new_values['reason']);
    }

    public function test_completeness_endpoint_returns_counts_for_viewers_only(): void
    {
        $this->actingAs($this->adviser)->getJson(route('scm.packets.completeness', $this->packet))
            ->assertOk()->assertJson(['narratives' => 3, 'ratings' => 1]);

        $stranger = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($stranger, $this->makeScmSection(7));
        $this->actingAs($stranger)->getJson(route('scm.packets.completeness', $this->packet))->assertForbidden();
    }
}
