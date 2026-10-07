<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAdjustmentControllerTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function att(array $change = [], string $reason = 'No slips in Q1'): array
    {
        return ['reason' => $reason, 'changes' => [array_merge(['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UA', 'value' => 2], $change)]];
    }

    private function caseBody(array $o = []): array
    {
        return array_merge(['student_id' => $this->sid, 'incident_date' => '2026-08-05', 'offense' => 'Tardiness', 'status' => 'filed', 'action_taken' => 'Warning', 'reason' => 'Backfill'], $o);
    }

    public function test_adviser_saves_attendance_overrides_and_resets_them(): void
    {
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($this->adviser)->putJson($url, $this->att())->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(2, ScmAttendanceOverride::first()->value);

        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => null], ''))->assertOk();
        $this->assertSame(0, ScmAttendanceOverride::count());
        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => null], ''))->assertOk();   // reset of nothing
    }

    public function test_validation_failures_are_422(): void
    {
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($this->adviser)->putJson($url, $this->att([], ''))->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => 40]))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['category' => 'ZZ']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['month' => '2027-05']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['student_id' => 999999]))->assertStatus(422);
        $this->assertSame(0, ScmAttendanceOverride::count());
    }

    public function test_other_sections_adviser_and_read_only_roles_are_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));
        $registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($other)->putJson($url, $this->att())->assertForbidden();
        $this->actingAs($registrar)->putJson($url, $this->att())->assertForbidden();
        $this->actingAs($registrar)->postJson(route('scm.packets.adjustments.cases.store', $this->packet), $this->caseBody())->assertForbidden();
    }

    public function test_ssd_chief_may_override_any_section(): void
    {
        $ssd = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.lock']);
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($ssd)->putJson($url, $this->att())->assertOk();
    }

    public function test_frozen_packets_cannot_be_adjusted(): void
    {
        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);

        $this->actingAs($this->adviser)->putJson(route('scm.packets.adjustments.attendance', $this->packet), $this->att())->assertStatus(422);
        $this->actingAs($this->adviser)->postJson(route('scm.packets.adjustments.cases.store', $this->packet), $this->caseBody())->assertStatus(422);
    }

    public function test_manual_case_create_update_delete_and_window_check(): void
    {
        $store = route('scm.packets.adjustments.cases.store', $this->packet);

        $id = $this->actingAs($this->adviser)->postJson($store, $this->caseBody())->assertOk()->json('case.id');
        $this->assertSame('Tardiness', ScmManualCase::find($id)->offense);

        $case = ScmManualCase::find($id);
        $this->actingAs($this->adviser)->putJson(route('scm.packets.adjustments.cases.update', [$this->packet, $case]), $this->caseBody(['status' => 'resolved']))->assertOk();
        $this->assertSame('resolved', $case->fresh()->status);

        $this->actingAs($this->adviser)->postJson($store, $this->caseBody(['incident_date' => '2026-10-05']))->assertStatus(422);
        $this->actingAs($this->adviser)->postJson($store, $this->caseBody(['status' => 'weird']))->assertStatus(422);

        $this->actingAs($this->adviser)->deleteJson(route('scm.packets.adjustments.cases.destroy', [$this->packet, $case]))->assertOk();
        $this->assertSame(0, ScmManualCase::count());
    }

    public function test_show_exposes_the_panel_only_to_those_who_can_override(): void
    {
        $this->actingAs($this->adviser)->get(route('scm.packets.show', $this->packet))
            ->assertInertia(fn ($page) => $page->where('abilities.override', true)
                ->where('adjustmentsPanel.students.0.id', $this->sid)
                ->has('viewModel.adjustments'));

        $registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);
        $this->actingAs($registrar)->get(route('scm.packets.show', $this->packet))
            ->assertInertia(fn ($page) => $page->where('abilities.override', false)->where('adjustmentsPanel', null));
    }

    public function test_cases_of_another_section_cannot_be_updated_or_deleted_through_this_packet(): void
    {
        $foreign = ScmManualCase::create(['section_id' => $this->makeScmSection(7)->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'Original', 'status' => 'filed', 'reason' => 'x']);

        $this->actingAs($this->adviser)->putJson(route('scm.packets.adjustments.cases.update', [$this->packet, $foreign]), $this->caseBody(['offense' => 'Hijacked']))->assertNotFound();
        $this->actingAs($this->adviser)->deleteJson(route('scm.packets.adjustments.cases.destroy', [$this->packet, $foreign]))->assertNotFound();

        $this->assertSame('Original', $foreign->fresh()->offense);
    }

    public function test_lock_holder_without_view_scope_cannot_override_another_section(): void
    {
        $scoped = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.lock']);
        $this->assignAdviser($scoped, $this->makeScmSection(7));

        $this->actingAs($scoped)->putJson(route('scm.packets.adjustments.attendance', $this->packet), $this->att())->assertForbidden();
        $this->assertSame(0, ScmAttendanceOverride::count());
    }
}
