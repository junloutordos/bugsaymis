<?php

namespace Tests\Feature\IPCRV2;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class IpcrV2StudentEvalDisplayTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    private const BY_STUDENTS = 'Satisfactory rating of teaching performance measured through the Teaching Performance Evaluation Tool by Students';

    private int $n = 0;

    /** @return array{0:IpcrV2Record, 1:IpcrV2CoreItem, 2:User} */
    private function fixture(string $status, bool $withResult = true): array
    {
        $teacher = $this->teacher();
        $subject = $this->subject('Subject '.(++$this->n));
        $load = $this->teach($teacher, $subject, $this->section());
        $period = IPCRRatingPeriod::create(['label' => 'Jan-Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $teacher->id, 'rating_period_id' => $period->id, 'status' => $status]);
        $function = EmployeeFunction::create([
            'user_id' => $teacher->id, 'function_type' => 'core', 'source_type' => 'load_assignment',
            'load_assignment_id' => $load->id, 'label' => 'Subject', 'academic_term_id' => $this->term()->id,
        ]);
        $item = IpcrV2CoreItem::create([
            'ipcr_v2_id' => $record->id, 'employee_function_id' => $function->id, 'label' => 'S',
            'success_indicator' => self::BY_STUDENTS, 'efficiency_rating' => 4, 'timeliness_rating' => 5, 'quality_rating' => 1,
        ]);
        if ($withResult) {
            Result::create([
                'period_id' => $this->period('finalized')->id, 'teacher_id' => $teacher->id, 'subject_id' => $subject->id, 'grade_level' => 10,
                'respondent_count' => 20, 'enrolled_count' => 20, 'gwa' => 4.0, 'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
            ]);
        }

        return [$record, $item, $teacher];
    }

    public function test_q_is_hidden_before_targets_approved_and_shown_after(): void
    {
        foreach (['New Target', 'For Review', 'Returned for Revision'] as $status) {
            [, $item] = $this->fixture($status);
            $this->assertNull($item->fresh()->quality_rating, $status);
        }
        [, $approved] = $this->fixture('Targets Approved');
        $this->assertEquals(4.0, $approved->fresh()->quality_rating);
    }

    public function test_row_average_uses_the_resolved_q_with_efficiency_and_timeliness(): void
    {
        [, $item] = $this->fixture('Targets Approved');

        $this->assertEquals(4.33, $item->fresh()->row_average);
    }

    public function test_item_is_flagged_for_the_frontend(): void
    {
        [, $item] = $this->fixture('Targets Approved');

        $this->assertTrue($item->fresh()->toArray()['student_eval_row']);
    }

    public function test_no_result_shows_nothing_even_at_targets_approved(): void
    {
        [, $item] = $this->fixture('Targets Approved', withResult: false);

        $this->assertNull($item->fresh()->quality_rating);
    }

    private function chiefFor(User $member): User
    {
        $role = Role::create(['name' => 'DivisionChief_'.uniqid()]);
        $role->permissions()->attach(collect(['ipcr.v2.view', 'ipcr.v2.approve', 'ipcr.v2.monitor'])
            ->map(fn ($n) => Permission::firstOrCreate(['name' => $n], ['module' => 'IPCR V2', 'description' => 'x'])->id));
        $dc = User::factory()->create();
        $dc->roles()->attach($role->id);
        $division = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $dc->id]);
        $dc->update(['division_id' => $division->id]);
        $member->update(['division_id' => $division->id]);

        return $dc;
    }

    public function test_division_chief_cannot_set_q_on_the_student_eval_row(): void
    {
        [$record, $item, $teacher] = $this->fixture('Targets Approved');
        $dc = $this->chiefFor($teacher);

        $this->actingAs($dc)->put(route('division-chief-ipcr-v2.rateCoreItem', ['id' => $record->id, 'coreItem' => $item->id]), [
            'quality_rating' => 1, 'efficiency_rating' => 4, 'timeliness_rating' => 5,
        ])->assertRedirect();

        $this->assertSame(1, (int) $item->fresh()->getRawOriginal('quality_rating'), 'posted Q must not overwrite the stored value');
        $this->assertEquals(4.33, $item->fresh()->getRawOriginal('row_average') + 0);
    }

    public function test_rating_is_422_when_the_evaluation_is_not_available(): void
    {
        [$record, $item, $teacher] = $this->fixture('Targets Approved', withResult: false);
        $dc = $this->chiefFor($teacher);

        $this->actingAs($dc)->putJson(route('division-chief-ipcr-v2.rateCoreItem', ['id' => $record->id, 'coreItem' => $item->id]), [
            'efficiency_rating' => 4, 'timeliness_rating' => 5,
        ])->assertStatus(422);
    }
}
