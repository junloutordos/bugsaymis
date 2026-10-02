<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmNarrativeTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->makeScmClassRecord('Math 1', [$this->sid => 45]);                       // a low grade
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function url(): string
    {
        return route('scm.packets.narratives.upsert', $this->packet);
    }

    private function payload(array $fields = ['reasons' => 'Overslept']): array
    {
        return ['student_id' => $this->sid, 'kind' => 'low_grade', 'subject_key' => 'MATH 1', 'fields' => $fields];
    }

    public function test_adviser_creates_then_updates_the_same_row(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload())->assertOk()->assertJson(['ok' => true]);
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => 'Transport problem', 'actions_adviser' => 'Parent conference']))->assertOk();

        $this->assertSame(1, ScmNarrative::count());
        $this->assertSame('Transport problem', ScmNarrative::first()->fields['reasons']);
        $this->assertSame($this->adviser->id, ScmNarrative::first()->updated_by);
    }

    public function test_the_saved_narrative_appears_in_the_view_model(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => 'Overslept']))->assertOk();

        $vm = app(ScmPacketService::class)->viewModel($this->packet->fresh());

        $this->assertSame('Overslept', $vm['documents']['low_grade_report']['entries'][0]['reasons']);
        $this->assertFalse($vm['documents']['low_grade_report']['entries'][0]['needs_narrative']);
    }

    public function test_another_adviser_cannot_write(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($this->url(), $this->payload())->assertForbidden();
        $this->assertSame(0, ScmNarrative::count());
    }

    public function test_user_without_the_edit_permission_cannot_write(): void
    {
        $viewer = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($viewer, $this->section);

        $this->actingAs($viewer)->putJson($this->url(), $this->payload())->assertForbidden();
    }

    public function test_frozen_packet_is_read_only(): void
    {
        $this->packet->update(['status' => 'submitted']);

        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload())->assertStatus(422);
    }

    public function test_unknown_field_and_unknown_kind_are_rejected(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['not_a_field' => 'x']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($this->url(), ['kind' => 'secret'] + $this->payload())->assertStatus(422);
        $this->assertSame(0, ScmNarrative::count());
    }

    public function test_field_longer_than_4000_characters_is_rejected(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => str_repeat('x', 4001)]))->assertStatus(422);
    }

    public function test_student_not_on_the_roster_is_rejected(): void
    {
        $stranger = $this->makeScmStudent('OTHER', 'Ola', 'M');                         // not enrolled in this section

        $this->actingAs($this->adviser)->putJson($this->url(), ['student_id' => $stranger] + $this->payload())->assertStatus(422);
        $this->assertSame(0, ScmNarrative::count());
    }
}
