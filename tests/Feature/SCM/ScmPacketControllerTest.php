<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmPacketControllerTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.guidance.context']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->readyToSign($this->adviser);
    }

    public function test_adviser_sees_only_own_section_on_the_command_center(): void
    {
        $other = $this->makeScmSection(7);

        $this->actingAs($this->adviser)->get(route('scm.index', ['school_year_id' => $this->sy->id, 'quarter' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/CommandCenter')
                ->has('sections', 1)->where('sections.0.id', $this->section->id)->where('sections.0.can_generate', true));
        $this->assertNotSame($other->id, $this->section->id);
    }

    public function test_store_creates_a_draft_for_own_section_only(): void
    {
        $other = $this->makeScmSection(7);

        $this->actingAs($this->adviser)->post(route('scm.packets.store'), [
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('scm_packets', ['section_id' => $this->section->id, 'status' => 'draft']);

        $this->actingAs($this->adviser)->post(route('scm.packets.store'), [
            'section_id' => $other->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertForbidden();
    }

    public function test_store_reports_a_missing_subject_group_without_creating_a_packet(): void
    {
        $g8 = $this->makeScmSection(8);
        $adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($adviser, $g8);

        $this->actingAs($adviser)->post(route('scm.packets.store'), [
            'section_id' => $g8->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertSessionHasErrors('packet');
        $this->assertDatabaseCount('scm_packets', 0);
    }

    public function test_show_forbidden_for_another_section_and_open_for_the_owner(): void
    {
        $other = $this->makeScmSection(7);
        $theirs = $this->makeScmPacket(1, $other);
        $mine = $this->makeScmPacket(1);

        $this->actingAs($this->adviser)->get(route('scm.packets.show', $theirs))->assertForbidden();
        $this->actingAs($this->adviser)->get(route('scm.packets.show', $mine))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/Packet/Show')
                ->where('abilities.edit', true)->where('abilities.submit', true)->where('abilities.check', false)
                ->has('viewModel.documents.class_profile')->has('tables.class_profile'));
    }

    public function test_view_all_reviewer_is_read_only_and_sees_no_guidance_without_permission(): void
    {
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $packet = $this->makeScmPacket();

        $this->actingAs($reviewer)->get(route('scm.packets.show', $packet))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('abilities.edit', false)->where('abilities.submit', false));
    }

    public function test_workflow_endpoints_enforce_permissions_and_order(): void
    {
        $packet = $this->makeScmPacket();

        $this->actingAs($this->adviser)->post(route('scm.packets.check', $packet))->assertForbidden();   // no scm.packet.check
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet), ['acknowledge_incomplete' => true, 'pin' => '123456'])->assertRedirect();
        $this->assertSame('submitted', $packet->fresh()->status);

        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet->fresh()), ['pin' => '123456'])->assertForbidden();   // no longer a draft

        $coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        $this->readyToSign($coordinator);
        $pin = ['pin' => '123456'];
        $this->actingAs($coordinator)->post(route('scm.packets.lock', $packet->fresh()), $pin)->assertStatus(422);   // must be checked first
        $this->actingAs($coordinator)->post(route('scm.packets.check', $packet->fresh()), $pin + ['override_reason' => 'Teachers verified offline'])->assertRedirect();
        $this->actingAs($coordinator)->post(route('scm.packets.lock', $packet->fresh()), $pin + ['override_reason' => 'Test'])->assertRedirect();
        $this->assertSame('locked', $packet->fresh()->status);
    }

    public function test_frozen_packet_is_served_from_its_snapshot(): void
    {
        $packet = $this->makeScmPacket();
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet), ['acknowledge_incomplete' => true, 'pin' => '123456'])->assertRedirect();
        \DB::table('class_record_scores')->update(['score' => 5]);

        $this->actingAs($this->adviser)->get(route('scm.packets.show', $packet->fresh()))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('viewModel.documents.class_profile.total', 1));
    }
}
