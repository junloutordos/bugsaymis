<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmReasonOverride;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmOverrideService;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmReasonOverrideTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $adviser;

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

        $d = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => '2026-07-06', 'taken_by' => $this->adviser->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $d->id, 'student_id' => $this->sid, 'status' => 'tardy', 'excused_status' => 'unexcused', 'remarks' => 'Traffic']);
    }

    private function manual(string $kind, string $reason, int $count, int $quarter = 1): ScmReasonOverride
    {
        return ScmReasonOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'quarter' => $quarter,
            'kind' => $kind, 'reason' => $reason, 'count' => $count, 'justification' => 'Remarks were not encoded']);
    }

    public function test_manual_list_replaces_only_its_own_kind(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $system = ['tardies' => ['traffic' => 1], 'absences' => ['sick' => 2], 'cutting' => []];

        [$reasons, $adj] = app(ScmOverrideService::class)->applyReasons($system, $this->section->id, $this->sy->id, 1);

        $this->assertSame(['overslept' => 4], $reasons['tardies']);
        $this->assertSame(['sick' => 2], $reasons['absences']);
        $this->assertSame(['tardies', 1, [['reason' => 'overslept', 'count' => 4]], 'Remarks were not encoded'],
            [$adj[0]['kind'], $adj[0]['system_total'], $adj[0]['rows'], $adj[0]['reason']]);
    }

    public function test_override_reaches_the_infraction_document_and_stays_in_its_quarter(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $this->manual('tardies', 'later quarter', 9, 2);

        $vm = app(ScmPacketService::class)->buildLive($this->packet);
        $rows = $vm['documents']['attendance_infraction']['reasons']['tardies'];

        $this->assertSame([['overslept', 4]], array_map(fn ($r) => [$r['reason'], $r['count']], $rows['rows']));
        $this->assertSame(4, $rows['total']);
        $this->assertCount(1, $vm['adjustments']['reasons']);
    }

    public function test_save_reasons_replaces_the_list_resets_audits_and_normalises(): void
    {
        $svc = app(ScmOverrideService::class);

        $svc->saveReasons($this->packet, 'tardies', [['reason' => '  Overslept ', 'count' => 2], ['reason' => 'overslept', 'count' => 1], ['reason' => 'Traffic', 'count' => 3]], 'Not encoded', $this->adviser->id);
        $this->assertSame(['overslept' => 3, 'traffic' => 3], ScmReasonOverride::orderBy('reason')->pluck('count', 'reason')->all());

        $svc->saveReasons($this->packet, 'tardies', [['reason' => 'Sick', 'count' => 1]], 'Edited', $this->adviser->id);
        $this->assertSame(['sick' => 1], ScmReasonOverride::pluck('count', 'reason')->all());

        $svc->saveReasons($this->packet, 'tardies', [], null, $this->adviser->id);          // reset
        $svc->saveReasons($this->packet, 'tardies', [], null, $this->adviser->id);          // reset again: no-op
        $this->assertSame(0, ScmReasonOverride::count());
        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.reasons')->where('auditable_id', $this->packet->id)->exists());
    }

    public function test_save_reasons_validation(): void
    {
        $svc = app(ScmOverrideService::class);

        foreach ([
            ['bogus', [['reason' => 'x', 'count' => 1]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 1]], ''],
            ['tardies', [['reason' => '   ', 'count' => 1]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 0]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 1000]], 'j'],
        ] as [$kind, $rows, $justification]) {
            try {
                $svc->saveReasons($this->packet, $kind, $rows, $justification, $this->adviser->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmReasonOverride::count());
            }
        }
    }

    public function test_panel_shows_system_and_manual_lists(): void
    {
        $this->manual('tardies', 'overslept', 4);

        $reasons = app(ScmOverrideService::class)->panel($this->packet)['reasons'];

        $this->assertSame([['reason' => 'traffic', 'count' => 1]], $reasons['tardies']['system']);
        $this->assertSame([['reason' => 'overslept', 'count' => 4]], $reasons['tardies']['manual']);
        $this->assertSame('Remarks were not encoded', $reasons['tardies']['justification']);
        $this->assertNull($reasons['absences']['manual']);
    }

    public function test_endpoint_permissions_validation_and_freeze(): void
    {
        $url = route('scm.packets.adjustments.reasons', $this->packet);
        $body = ['kind' => 'tardies', 'rows' => [['reason' => 'Overslept', 'count' => 3]], 'justification' => 'Not encoded'];
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($url, $body)->assertForbidden();
        $this->actingAs($this->adviser)->putJson($url, ['kind' => 'bogus'] + $body)->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, ['justification' => ''] + $body)->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertOk();
        $this->assertSame(3, ScmReasonOverride::first()->count);

        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertStatus(422);
    }

    public function test_appendix_partial_lists_the_manual_reasons(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $vm = app(ScmPacketService::class)->buildLive($this->packet);

        $html = view('scm._adjustments', ['adj' => $vm['adjustments']])->render();

        foreach (['Underlying reasons', 'Tardies', 'overslept (4)', 'Remarks were not encoded'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
