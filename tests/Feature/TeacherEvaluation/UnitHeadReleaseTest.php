<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\User;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class UnitHeadReleaseTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function unit(User $head, string $name): AcademicUnit
    {
        return AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'U'.uniqid(), 'name' => $name,
            'unit_type' => 'junior_high', 'head_user_id' => $head->id, 'is_active' => true,
        ]);
    }

    private function place(array $teachers, AcademicUnit $unit): void
    {
        DB::table('users')->whereIn('id', collect($teachers)->pluck('id')->all())->update(['academic_unit_id' => $unit->id]);
    }

    public function test_groups_teachers_by_their_unit_head(): void
    {
        $this->sy();
        $headA = $this->userWithRole('AUH', [], ['name' => 'Head A']);
        $headB = $this->userWithRole('AUH', [], ['name' => 'Head B']);
        $a1 = $this->teacher('Teacher A1');
        $a2 = $this->teacher('Teacher A2');
        $b1 = $this->teacher('Teacher B1');
        $this->place([$a1, $a2], $this->unit($headA, 'Unit A'));
        $this->place([$b1], $this->unit($headB, 'Unit B'));

        $map = app(UnitResolver::class)->headsFor([$a1->id, $a2->id, $b1->id]);

        $this->assertEqualsCanonicalizing([$a1->id, $a2->id], $map[$headA->id]);
        $this->assertSame([$b1->id], $map[$headB->id]);
        $this->assertCount(2, $map);
    }

    public function test_unassigned_teacher_maps_to_cid_chief(): void
    {
        $this->sy();
        $chief = $this->userWithRole('CID Chief', [], ['name' => 'Chief']);
        $loner = $this->teacher('Loner');

        $map = app(UnitResolver::class)->headsFor([$loner->id]);

        $this->assertSame([$loner->id], $map[$chief->id]);
    }

    public function test_inactive_head_falls_back_to_cid_chief(): void
    {
        $this->sy();
        $chief = $this->userWithRole('CID Chief', [], ['name' => 'Chief']);
        $gone = $this->userWithRole('AUH', [], ['name' => 'Gone', 'status' => 'inactive']);
        $t = $this->teacher('Teacher X');
        $this->place([$t], $this->unit($gone, 'Unit Gone'));

        $map = app(UnitResolver::class)->headsFor([$t->id]);

        $this->assertSame([$t->id], $map[$chief->id]);
        $this->assertArrayNotHasKey($gone->id, $map);
    }

    public function test_head_of_two_units_is_one_key(): void
    {
        $this->sy();
        $head = $this->userWithRole('AUH', [], ['name' => 'Double Head']);
        $t1 = $this->teacher('Teacher One');
        $t2 = $this->teacher('Teacher Two');
        $this->place([$t1], $this->unit($head, 'Unit One'));
        $this->place([$t2], $this->unit($head, 'Unit Two'));

        $map = app(UnitResolver::class)->headsFor([$t1->id, $t2->id]);

        $this->assertCount(1, $map);
        $this->assertEqualsCanonicalizing([$t1->id, $t2->id], $map[$head->id]);
    }
}
