<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Role;
use App\Models\Permission;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2ReminderService;
use App\Services\IPCRV2\Rating\RowRatingService;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

/** The smaller faults left over from the row-rater reviews. */
class RatingPolishTest extends TestCase
{
    use RefreshDatabase;
    use CreatesTeacherEvaluationFixtures, RatingChainFixtures, RowRatingFixtures {
        RowRatingFixtures::period insteadof CreatesTeacherEvaluationFixtures;
        CreatesTeacherEvaluationFixtures::period as evaluationPeriod;
        CreatesTeacherEvaluationFixtures::term insteadof RatingChainFixtures;
        CreatesTeacherEvaluationFixtures::subject insteadof RatingChainFixtures;
    }

    private User $chief;
    private User $ratee;
    private User $old;
    private User $new;
    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->division = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->chief = $this->viewer('Chief', 'DivisionChief');
        $this->division->update(['division_chief_id' => $this->chief->id]);
        $this->ratee = $this->viewer('Ratee', 'Employee', ['division_id' => $this->division->id]);
        $this->old = $this->viewer('Old', 'Employee');
        $this->new = $this->viewer('New', 'Employee');
    }

    private function viewer(string $name, string $role, array $attributes = []): User
    {
        $user = $this->withRole($this->person($name, $attributes + ['email' => strtolower($name).'@crc.pshs.edu.ph']), $role);
        Role::where('name', $role)->first()->permissions()->syncWithoutDetaching(Permission::where('name', 'ipcr.v2.view')->pluck('id'));

        return $user->fresh();
    }

    private function row(IpcrV2Record $record, array $attributes = [])
    {
        return $this->support($record, $attributes + ['rater_id' => $this->old->id]);
    }

    private function scores(): array
    {
        return ['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5];
    }

    // Two people acting at once: each action must read the row as it is now, not as it was when loaded.

    public function test_a_rater_holding_a_stale_row_cannot_rate_after_it_moved(): void
    {
        $item = $this->row($this->record($this->ratee));
        $stale = $item->fresh();
        $item->update(['rater_id' => $this->new->id]);

        $this->expectException(HttpException::class);
        app(RowRatingService::class)->rate($this->old, $stale, $this->scores());
    }

    public function test_a_stale_row_cannot_be_rated_after_it_was_marked_not_applicable(): void
    {
        $item = $this->row($this->record($this->ratee));
        $stale = $item->fresh();
        $item->update(['na_requested_by' => $this->old->id, 'na_reason' => 'x']);

        $this->expectException(ValidationException::class);
        app(RowRatingService::class)->rate($this->old, $stale, $this->scores());
    }

    public function test_a_stale_row_cannot_be_reassigned_after_it_was_rated(): void
    {
        $item = $this->row($this->record($this->ratee));
        $stale = $item->fresh();
        $item->update($this->scores() + ['row_average' => 5]);

        $this->expectException(ValidationException::class);
        app(RowRatingService::class)->reassign($this->chief, $stale, $this->new, 'On leave');
    }

    public function test_the_new_rater_is_not_chased_the_day_after_receiving_the_row(): void
    {
        $record = $this->record($this->ratee);
        $record->update(['submitted_for_rating_at' => Carbon::today()->subDays(30)]);
        $item = $this->row($record);

        app(RowRatingService::class)->reassign($this->chief, $item, $this->new, 'On leave');

        $this->assertSame(0, app(IpcrV2ReminderService::class)->remindRaters(Carbon::tomorrow())['sent']);
        $this->assertSame(1, app(IpcrV2ReminderService::class)->remindRaters(Carbon::today()->addDays(30))['sent']);
    }

    public function test_the_rating_page_looks_student_results_up_once(): void
    {
        $evaluation = $this->evaluationPeriod('finalized')->id;
        foreach (['One', 'Two', 'Three'] as $name) {
            $teacher = $this->teacher();
            $subject = $this->subject($name);
            $load = $this->teach($teacher, $subject, $this->section());
            $function = EmployeeFunction::create([
                'user_id' => $teacher->id, 'function_type' => 'core', 'source_type' => 'load_assignment',
                'load_assignment_id' => $load->id, 'label' => $name, 'academic_term_id' => $this->term()->id,
            ]);
            $this->core($this->record($teacher), ['employee_function_id' => $function->id, 'rater_id' => $this->old->id, 'success_indicator' => 'Teaching Performance Evaluation Tool by Students']);
            Result::create([
                'period_id' => $evaluation, 'teacher_id' => $teacher->id, 'subject_id' => $subject->id, 'grade_level' => 10,
                'respondent_count' => 20, 'enrolled_count' => 20, 'gwa' => 4.5, 'item_scores' => [], 'section_scores' => [], 'section_breakdown' => [],
            ]);
        }

        DB::enableQueryLog();
        $this->actingAs($this->old)->get(route('ipcr-v2.rating.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows', 3)->where('rows.2.student_eval.value', 4.5));

        $table = '`'.(new Result)->getTable().'`';
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], "from {$table}")));
    }

    public function test_the_employee_sees_which_columns_the_plan_switched_off(): void
    {
        $this->enableRowRaters();
        $record = $this->record($this->ratee, 'Targets Approved', 1);
        $this->core($record, ['work_distribution_plan_id' => $this->plan('Do it', ['quality_applies' => false])->id]);

        $this->actingAs($this->ratee)->get(route('employee-ipcr-v2.show', $record->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('ipcr.core_items.0.self_off', ['quality']));
    }

    public function test_a_chief_also_listed_on_an_inactive_division_sees_the_active_one(): void
    {
        $this->division->update(['division_chief_id' => null]);
        Division::create(['division_name' => 'Old', 'status' => 'not_active', 'division_chief_id' => $this->chief->id]);
        $active = Division::create(['division_name' => 'SSD', 'status' => 'active', 'division_chief_id' => $this->chief->id]);
        $this->ratee->update(['division_id' => $active->id]);
        $this->row($this->record($this->ratee));

        $this->actingAs($this->chief)->get(route('ipcr-v2.rating.progress'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('summary.divisions', 1)->where('summary.divisions.0.name', 'SSD'));
    }

    public function test_the_progress_page_says_who_can_move_a_row_the_viewer_cannot(): void
    {
        $this->row($this->record($this->ratee), ['rater_id' => null]);

        $this->actingAs($this->viewer('Hr', 'HR'))->get(route('ipcr-v2.rating.progress'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('summary.unassigned.0.can_reassign', false)->where('summary.unassigned.0.handler', 'Chief'));
        $this->actingAs($this->chief)->get(route('ipcr-v2.rating.progress'))
            ->assertInertia(fn ($page) => $page->where('summary.unassigned.0.can_reassign', true));
    }

    // Send back and Remind, by the primary supervisor rather than an Administrator.

    public function test_the_primary_supervisor_can_remind_and_send_back(): void
    {
        $record = $this->record($this->ratee);
        $item = $this->row($record);

        $this->actingAs($this->chief)->post(route('ipcr-v2.rating.remind', ['support', $item->id]))->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->chief)->post(route('ipcr-v2.rating.send-back', $record->id), ['reason' => 'Add evidence'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Targets Approved', $record->fresh()->status);
    }
}
