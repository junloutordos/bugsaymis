<?php

namespace Tests\Feature\Seaap;

use App\Models\FacultyLoading\Designation;
use App\Models\Seaap\Release;
use App\Models\Seaap\Task;
use App\Services\Seaap\PeriodService;
use App\Services\Seaap\SeaapAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSeaapFixtures;
use Tests\TestCase;

class PeriodTest extends TestCase
{
    use CreatesSeaapFixtures, RefreshDatabase;

    public function test_the_questionnaire_has_twenty_items_in_four_dimensions(): void
    {
        $this->assertSame(range(1, 20), array_keys(config('seaap.items')));
        $this->assertCount(4, config('seaap.dimensions'));
        $listed = collect(config('seaap.dimensions'))->flatMap(fn ($d) => $d['items'])->sort()->values()->all();
        $this->assertSame(range(1, 20), $listed);
    }

    public function test_opening_gives_one_task_per_member_of_a_club_with_an_adviser(): void
    {
        $club = $this->club();
        $this->member($club);
        $this->member($club, 'Santos');
        $this->member($club, 'Gone')->update(['status' => 'withdrawn']);
        $orphan = $this->club('Chess');
        $this->member($orphan, 'Cruz');
        $orphan->update(['adviser_id' => null]);

        $period = $this->opened();

        $this->assertSame(2, Task::where('period_id', $period->id)->count());
        $this->assertSame($club->adviser_id, (int) Task::first()->adviser_id);
        $this->assertSame('open', $period->status);
    }

    public function test_only_one_evaluation_is_open_at_a_time(): void
    {
        $this->opened();

        $this->expectException(\DomainException::class);
        app(PeriodService::class)->open($this->period('2nd_semester'), $this->staff());
    }

    public function test_sync_follows_a_new_adviser_clears_the_draft_and_drops_ex_members(): void
    {
        $club = $this->club();
        $stays = $this->member($club);
        $leaves = $this->member($club, 'Santos');
        $period = $this->opened();
        Task::where('student_id', $stays->student_id)->update(['status' => 'in_progress', 'draft' => json_encode(['answers' => [1 => 5]])]);

        $new = $this->staff();
        $club->update(['adviser_id' => $new->id]);
        $leaves->update(['status' => 'withdrawn']);
        $this->member($club, 'Newcomer');

        $result = app(PeriodService::class)->sync($period);

        $this->assertSame(['created' => 1, 'removed' => 1, 'updated' => 1], $result);
        $task = Task::where('student_id', $stays->student_id)->first();
        $this->assertSame($new->id, (int) $task->adviser_id);
        $this->assertNull($task->draft);
        $this->assertSame('pending', $task->status);
    }

    public function test_a_closed_evaluation_cannot_reopen_once_a_result_is_released(): void
    {
        $club = $this->club();
        $this->member($club);
        $period = $this->opened();
        $service = app(PeriodService::class);
        $service->close($period, $this->staff());
        Release::create(['period_id' => $period->id, 'alp_program_cycle_id' => $club->id, 'adviser_id' => $club->adviser_id, 'released_by' => 1, 'released_at' => now()]);

        $this->expectException(\DomainException::class);
        $service->reopen($period->fresh(), $this->staff());
    }

    public function test_who_may_manage_and_who_may_see_all_results(): void
    {
        $access = app(SeaapAccess::class);
        $coordinator = $this->staff();
        $category = \App\Models\FacultyLoading\DesignationCategory::firstOrCreate(['code' => 'COORD'], ['name' => 'Coordinatorship']);
        $designation = Designation::firstOrCreate(['code' => 'COORD-ALP'], ['designation_category_id' => $category->id, 'name' => 'ALP Coordinator', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $this->assignDesignation($coordinator, $designation);
        $director = $this->staff();
        $director->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD'])->id);
        $adviser = $this->staff(['alp.view', 'alp.advise']);

        $this->assertTrue($access->canManage($coordinator));
        $this->assertTrue($access->canManage($this->staff(['alp.coordinate'])));
        $this->assertFalse($access->canManage($director->fresh()));
        $this->assertTrue($access->canViewAll($director->fresh()));
        $this->assertFalse($access->canViewAll($adviser));
    }

    private function assignDesignation($user, Designation $designation): void
    {
        $load = \App\Models\FacultyLoading\FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'teaching_units' => 0, 'total_units' => 0, 'full_load_threshold' => 18, 'load_status' => 'underload',
        ]);
        \App\Models\FacultyLoading\LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy()->id,
            'academic_term_id' => $this->term()->id, 'designation_id' => $designation->id, 'assignment_type' => 'admin',
            'load_units' => 3,
        ]);
    }
}
