<?php

namespace Tests\Feature\SCM;

use App\Models\User;
use App\Services\SCM\ScmAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAccessTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(8);
    }

    public function test_adviser_edits_and_views_only_own_section(): void
    {
        $adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $other = $this->makeScmSection(8);
        $this->assignAdviser($adviser, $this->section);

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canEditSection($adviser, $this->section->id));
        $this->assertTrue($access->canViewSection($adviser, $this->section->id));
        $this->assertFalse($access->canEditSection($adviser, $other->id));
        $this->assertFalse($access->canViewSection($adviser, $other->id));
        $this->assertSame([$this->section->id], $access->visibleSectionIds($adviser));
    }

    public function test_grade_wide_coordinator_views_grade_but_cannot_edit(): void
    {
        $coordinator = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $second = $this->makeScmSection(8);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG8');

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canViewSection($coordinator, $this->section->id));
        $this->assertTrue($access->canViewSection($coordinator, $second->id));
        $this->assertFalse($access->canEditSection($coordinator, $this->section->id));
    }

    public function test_view_all_reviewer_is_read_only(): void
    {
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canViewSection($reviewer, $this->section->id));
        $this->assertFalse($access->canEditSection($reviewer, $this->section->id));
        $this->assertNull($access->visibleSectionIds($reviewer));
    }

    public function test_user_without_permissions_sees_nothing(): void
    {
        $nobody = User::factory()->create();

        $access = app(ScmAccess::class);
        $this->assertFalse($access->canViewSection($nobody, $this->section->id));
        $this->assertSame([], $access->visibleSectionIds($nobody));
    }
}
