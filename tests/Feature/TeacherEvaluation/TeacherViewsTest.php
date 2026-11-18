<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class TeacherViewsTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;
    private $auh;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny', 'More icebreakers'], ['Clear', null]]);
        $this->respondAll($a, 3, [['Nice', null], ['Okay', null]]);
        $this->finalizePeriod($this->period);

        $this->auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'RES', 'name' => 'Research Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $this->auh->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $this->ganzon->id)->update(['academic_unit_id' => $unit->id]);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function release(string $teacherName, bool $approvedRemarks = true): void
    {
        $this->resultOf($teacherName)->update([
            'released_at' => now(), 'release_version' => 1,
            'remarks_positive' => 'Clear lessons.', 'remarks_status' => $approvedRemarks ? 'approved' : 'draft',
        ]);
    }

    private function asTeacher($user)
    {
        return $this->actingAs($this->grantTo($user, ['cid.teacher-eval.view-own']));
    }

    private function grantTo($user, array $permissions)
    {
        $role = \App\Models\Role::create(['name' => 'T '.uniqid()]);
        foreach ($permissions as $p) {
            $role->permissions()->attach(\App\Models\Permission::firstOrCreate(['name' => $p], ['module' => 'CID', 'description' => $p]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    public function test_my_evaluations_lists_only_periods_with_released_results_for_that_teacher(): void
    {
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('periods', 0));

        $this->release('Mary Ann Ganzon');
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->has('periods', 1)->where('periods.0.name', '2nd Semester Evaluation')->where('periods.0.overall', 5));

        $this->asTeacher($this->abando)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->has('periods', 0));
    }

    public function test_my_evaluation_is_404_until_something_is_released(): void
    {
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))->assertNotFound();
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.pdf', $this->period))->assertNotFound();
    }

    public function test_my_evaluation_shows_comments_and_approved_remarks_for_a_class_above_the_minimum(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('sheets.0.subject', 'STEM Research 1')
                ->where('sheets.0.comments_withheld', false)
                ->where('sheets.0.remarks.positive', 'Clear lessons.')
                ->has('sheets.0.comments.strengths', 2));
    }

    public function test_small_class_comments_and_unapproved_remarks_are_withheld_from_the_teacher(): void
    {
        $this->release('Darrell Abando', approvedRemarks: false);

        $this->asTeacher($this->abando)->get(route('my-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->where('sheets.0.comments_withheld', true)
                ->has('sheets.0.comments.strengths', 0)->where('sheets.0.remarks', null));
    }

    public function test_a_teacher_never_sees_another_teachers_results(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->abando)->get(route('my-evaluations.show', $this->period))->assertNotFound();
    }

    public function test_teacher_pdf_downloads_the_released_packet(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.pdf', $this->period))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_my_evaluations_requires_the_view_own_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('my-evaluations.index'))->assertForbidden();
    }

    public function test_auh_sees_only_released_results_of_teachers_in_their_unit(): void
    {
        $this->release('Mary Ann Ganzon');
        $this->release('Darrell Abando'); // not in the AUH's unit
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);

        $this->actingAs($auh)->get(route('unit-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('selected.name', '2nd Semester Evaluation')
                ->has('data.units', 1)->where('data.units.0.name', 'Research Unit')
                ->has('data.units.0.rows', 1)->where('data.units.0.rows.0.teacher', 'Mary Ann Ganzon')
                ->where('unit_mean', 5));
    }

    public function test_auh_cannot_open_results_outside_their_unit_or_unreleased_ones(): void
    {
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $abando = $this->resultOf('Darrell Abando');

        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $ganzon]))->assertNotFound(); // unreleased
        $this->release('Mary Ann Ganzon');
        $this->release('Darrell Abando');
        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $ganzon]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $abando]))->assertForbidden(); // other unit
    }

    public function test_unit_evaluations_requires_the_view_unit_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('unit-evaluations.index'))->assertForbidden();
    }

    public function test_unit_results_show_exposes_stats_scoped_to_the_head(): void
    {
        $this->release('Mary Ann Ganzon');
        $this->release('Darrell Abando'); // other unit: must not count
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);

        $this->actingAs($auh)->get(route('unit-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->where('stats.teachers', 1)->where('stats.results', 1)
                ->where('stats.mean', 5)->where('stats.below_threshold', 0)
                ->where('stats.unit_names', ['Research Unit'])
                ->where('stats.followup_held', 0)->where('stats.followup_total', 1));
    }

    public function test_my_evaluations_rows_carry_version_and_new_flag(): void
    {
        $this->release('Mary Ann Ganzon');
        $this->resultOf('Mary Ann Ganzon')->update(['release_version' => 2]);

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->where('periods.0.version', 2)->where('periods.0.is_new', true));

        $this->resultOf('Mary Ann Ganzon')->update(['released_at' => now()->subDays(30)]);
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->where('periods.0.is_new', false));
    }

    public function test_my_evaluation_show_exposes_release_signature_without_heavy_assets(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $this->resultOf('Mary Ann Ganzon')->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $this->releaseSigned($this->period, [$this->resultOf('Mary Ann Ganzon')->id]);

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->whereType('release_signature.name', 'string')->has('release_signature.signed_at')
                ->missing('release_signature.qr_svg_base64')->missing('summary.release_signature')->missing('summary.release_signatures')->missing('sheets.0.release_signature'));
    }

    public function test_unsigned_release_has_null_signature_prop(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->where('release_signature', null));
    }

    public function test_unit_results_show_exposes_the_release_signature(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $this->resultOf('Mary Ann Ganzon')->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $this->releaseSigned($this->period, [$this->resultOf('Mary Ann Ganzon')->id]);
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);

        $this->actingAs($auh)->get(route('unit-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->whereType('release_signature.name', 'string')->missing('data.release_signature')->missing('data.release_signatures'));
    }
}
