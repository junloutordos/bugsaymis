<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmStudentOverride;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmOverrideService;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmScholarOverrideTest extends TestCase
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
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $this->enrollScm($this->sid);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function override(string $value, array $o = []): ScmStudentOverride
    {
        return ScmStudentOverride::create($o + ['school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'field' => 'scholar', 'value' => $value, 'reason' => 'Record shows the wrong category']);
    }

    public function test_label_mapping_matches_the_students_table(): void
    {
        $this->assertSame('Regional', ScmOverrideService::scholarLabel('Regional Scholar'));
        $this->assertSame('City', ScmOverrideService::scholarLabel('CITY'));
        $this->assertNull(ScmOverrideService::scholarLabel(null));
    }

    public function test_override_replaces_the_scholar_and_is_listed_as_an_adjustment(): void
    {
        $this->override('Regional');

        $data = app(ScmDataCollector::class)->collect($this->packet);

        $this->assertSame('Regional', $data['students'][0]['scholar']);
        $this->assertSame(['City', 'Regional', 'ALPHA, Al X.'], [
            $data['adjustments']['profile'][0]['system'], $data['adjustments']['profile'][0]['value'], $data['adjustments']['profile'][0]['name'],
        ]);
    }

    public function test_none_clears_the_category_and_the_override_applies_to_every_quarter(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $this->override('None');

        $q1 = app(ScmPacketService::class)->buildLive($this->packet);
        $q2 = app(ScmPacketService::class)->buildLive($this->makeScmPacket(2));

        $this->assertNull($q1['roster'][0]['scholar']);
        $this->assertNull($q2['roster'][0]['scholar']);
        $this->assertSame('None', $q1['adjustments']['profile'][0]['value']);
    }

    public function test_withdrawn_students_override_is_ignored(): void
    {
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M', ['schocat' => 'City']);
        $this->enrollScm($gone, null, 'withdrawn');
        $this->override('Regional', ['student_id' => $gone]);

        $this->assertSame([], app(ScmDataCollector::class)->collect($this->packet)['adjustments']['profile']);
    }

    public function test_save_scholar_upserts_resets_audits_and_validates(): void
    {
        $svc = app(ScmOverrideService::class);
        $user = $this->adviser;

        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => 'Regional']], 'Wrong record', $user->id);
        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => 'City']], 'Corrected', $user->id);
        $this->assertSame([1, 'City'], [ScmStudentOverride::count(), ScmStudentOverride::first()->value]);

        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => null]], null, $user->id);
        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => null]], null, $user->id);   // reset of nothing is a no-op
        $this->assertSame(0, ScmStudentOverride::count());
        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.scholar')->where('auditable_id', $this->packet->id)->exists());

        foreach ([
            [[['student_id' => $this->sid, 'value' => 'City']], ''],
            [[['student_id' => $this->sid, 'value' => 'Galactic']], 'r'],
            [[['student_id' => 999999, 'value' => 'City']], 'r'],
        ] as [$changes, $reason]) {
            try {
                $svc->saveScholar($this->packet, $changes, $reason, $user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmStudentOverride::count());
            }
        }
    }

    public function test_panel_lists_system_and_override_per_student(): void
    {
        $this->override('Regional');

        $row = app(ScmOverrideService::class)->panel($this->packet)['scholars'][$this->sid];

        $this->assertSame(['City', 'Regional'], [$row['system'], $row['override']]);
    }

    public function test_endpoint_permissions_and_validation(): void
    {
        $url = route('scm.packets.adjustments.profile', $this->packet);
        $body = ['reason' => 'Wrong record', 'changes' => [['student_id' => $this->sid, 'value' => 'Regional']]];
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($url, $body)->assertForbidden();
        $this->actingAs($this->adviser)->putJson($url, ['changes' => [['student_id' => $this->sid, 'value' => 'Galactic']], 'reason' => 'r'])->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertOk();
        $this->assertSame('Regional', ScmStudentOverride::first()->value);

        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertStatus(422);                     // frozen
    }

    public function test_appendix_partial_lists_scholar_changes(): void
    {
        $this->override('Regional');
        $vm = app(ScmPacketService::class)->buildLive($this->packet);

        $html = view('scm._adjustments', ['adj' => $vm['adjustments']])->render();

        foreach (['Scholar category', 'ALPHA, Al X.', 'City', 'Regional', 'Record shows the wrong category'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
