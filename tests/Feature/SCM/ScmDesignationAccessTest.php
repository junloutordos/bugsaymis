<?php

namespace Tests\Feature\SCM;

use App\Models\FacultyLoading\Section;
use App\Models\User;
use App\Services\SCM\ScmAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmDesignationAccessTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private Section $g9;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->g9 = $this->makeScmSection(9);
    }

    private function faculty(): User
    {
        return $this->grant(User::factory()->create(), ['scm.packet.view']);
    }

    private function access(): ScmAccess
    {
        return app(ScmAccess::class);
    }

    public function test_grade_coordinator_can_check_their_range_only(): void
    {
        $coordinator = $this->faculty();
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG7&8');

        $this->assertTrue($this->access()->canCheck($coordinator, $this->section->id));
        $this->assertFalse($this->access()->canCheck($coordinator, $this->g9->id));
    }

    public function test_coordinator_cannot_check_the_section_they_advise_themselves(): void
    {
        $coordinator = $this->faculty();
        $mine = $this->makeScmSection(7);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG7&8');
        $this->assignAdviser($coordinator, $mine);

        $this->assertFalse($this->access()->canCheck($coordinator, $mine->id));
        $this->assertTrue($this->access()->canCheck($coordinator, $this->section->id));
    }

    public function test_plain_adviser_and_user_without_designation_cannot_check(): void
    {
        $adviser = $this->faculty();
        $this->assignAdviser($adviser, $this->section);

        $this->assertFalse($this->access()->canCheck($adviser, $this->section->id));
        $this->assertFalse($this->access()->canCheck($this->faculty(), $this->section->id));
    }

    public function test_check_permission_holders_can_check_any_visible_section(): void
    {
        $registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);

        $this->assertTrue($this->access()->canCheck($registrar, $this->section->id));
        $this->assertTrue($this->access()->canCheck($registrar, $this->g9->id));
    }

    public function test_ssd_chief_by_designation_or_by_division_can_lock_but_others_cannot(): void
    {
        $byDesignation = $this->faculty();
        $this->assignDesignation($byDesignation, 'SSD-Chief');
        $byDivision = $this->faculty();
        $this->makeDivision('SSD', $byDivision);
        $acid = $this->faculty();
        $this->assignDesignation($acid, 'ACIDAA');
        $checker = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);

        $this->assertTrue($this->access()->canLock($byDesignation, $this->section->id));
        $this->assertTrue($this->access()->canLock($byDivision, $this->section->id));
        $this->assertFalse($this->access()->canLock($acid, $this->section->id));
        $this->assertFalse($this->access()->canLock($checker, $this->section->id));
    }

    public function test_a_division_chief_of_another_division_cannot_lock(): void
    {
        $fad = $this->faculty();
        $this->makeDivision('FAD', $fad);

        $this->assertFalse($this->access()->canLock($fad, $this->section->id));
    }

    public function test_reviewer_designations_see_every_section_read_only(): void
    {
        foreach (['ACIDAA', 'ACIDSA', 'CID-Chief', 'SSD-Chief'] as $code) {
            $user = $this->faculty();
            $this->assignDesignation($user, $code);

            $this->assertNull($this->access()->visibleSectionIds($user), $code);
            $this->assertTrue($this->access()->canViewSection($user, $this->g9->id), $code);
            $this->assertFalse($this->access()->canEditSection($user, $this->g9->id), $code);
        }

        $adviser = $this->faculty();
        $this->assignAdviser($adviser, $this->section);
        $this->assertSame([$this->section->id], $this->access()->visibleSectionIds($adviser));
    }

    public function test_division_chiefs_are_reviewers_too(): void
    {
        $chief = $this->faculty();
        $this->makeDivision('OCD', $chief);

        $this->assertNull($this->access()->visibleSectionIds($chief));
    }

    public function test_workflow_endpoints_follow_the_designations(): void
    {
        $coordinator = $this->faculty();
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG7&8');
        $ssd = $this->faculty();
        $this->assignDesignation($ssd, 'SSD-Chief');
        $acid = $this->faculty();
        $this->assignDesignation($acid, 'ACIDAA');
        $packet = $this->makeScmPacket();
        $packet->update(['status' => 'submitted']);

        $this->readyToSign($coordinator);
        $this->readyToSign($ssd);
        $pin = ['pin' => '123456'];
        $this->actingAs($ssd)->postJson(route('scm.packets.check', $packet), $pin)->assertForbidden();          // SSD chief locks, does not check
        $this->actingAs($coordinator)->postJson(route('scm.packets.check', $packet), $pin)->assertOk();
        $this->assertSame('checked', $packet->fresh()->status);

        $this->actingAs($acid)->postJson(route('scm.packets.lock', $packet), $pin)->assertForbidden();
        $this->actingAs($coordinator)->postJson(route('scm.packets.lock', $packet), $pin)->assertForbidden();
        $this->actingAs($ssd)->postJson(route('scm.packets.lock', $packet), $pin)->assertOk();
        $this->assertSame('locked', $packet->fresh()->status);
    }

    public function test_coordinator_can_return_a_submitted_packet_of_their_range(): void
    {
        $coordinator = $this->faculty();
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG7&8');
        $packet = $this->makeScmPacket();
        $packet->update(['status' => 'submitted']);
        $other = $this->makeScmPacket(1, $this->g9);
        $other->update(['status' => 'submitted']);

        $this->actingAs($coordinator)->postJson(route('scm.packets.return', $other), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($coordinator)->postJson(route('scm.packets.return', $packet), ['reason' => 'Please fix the narrative'])->assertOk();
        $this->assertSame('draft', $packet->fresh()->status);
    }
}
