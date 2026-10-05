<?php

namespace Tests\Feature\Reports;

use App\Models\Division;
use App\Services\Reports\ReportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class ReportScopeTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private function divisions(): array
    {
        return [
            Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']),
            Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']),
        ];
    }

    public function test_all_divisions_permission_sees_everyone(): void
    {
        [$cid, $fad] = $this->divisions();
        $a = $this->employee(['division_id' => $cid->id]);
        $b = $this->employee(['division_id' => $fad->id]);
        $viewer = $this->viewerWith(['reports.hr', 'reports.all-divisions']);

        $ids = ReportScope::employees($viewer, null)->pluck('users.id')->all();

        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
        $this->assertNull(ReportScope::divisionIds($viewer));
    }

    public function test_division_chief_sees_only_chaired_and_own_division(): void
    {
        [$cid, $fad] = $this->divisions();
        $chief = $this->viewerWith(['reports.hr'], ['division_id' => $cid->id]);
        $cid->update(['division_chief_id' => $chief->id]);
        $mine = $this->employee(['division_id' => $cid->id]);
        $other = $this->employee(['division_id' => $fad->id]);

        $ids = ReportScope::employees($chief, null)->pluck('users.id')->all();

        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_requesting_another_division_returns_nothing_for_restricted_viewer(): void
    {
        [$cid, $fad] = $this->divisions();
        $chief = $this->viewerWith(['reports.hr'], ['division_id' => $cid->id]);
        $this->employee(['division_id' => $fad->id]);

        $this->assertSame([], ReportScope::divisionFilter($chief, $fad->id));
        $this->assertCount(0, ReportScope::employees($chief, $fad->id)->get());
    }

    public function test_students_and_parents_are_not_employees(): void
    {
        $viewer = $this->viewerWith(['reports.hr', 'reports.all-divisions']);
        $student = $this->employee(['account_type' => 'student']);

        $this->assertNotContains($student->id, ReportScope::employees($viewer, null)->pluck('users.id')->all());
    }
}
