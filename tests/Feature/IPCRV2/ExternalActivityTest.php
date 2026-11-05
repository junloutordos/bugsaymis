<?php

namespace Tests\Feature\IPCRV2;

use App\Models\CommitteeTask;
use App\Models\CommitteeTaskUpdate;
use App\Models\Division;
use App\Models\EmployeeFunction;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\Role;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2MonitoringService;
use App\Services\IPCRV2\IpcrV2TrailService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Phase 6: tagged Submission Ratings and committee-board posts count as activity without touching the diary. */
class ExternalActivityTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;
    private User $chief;
    private User $employee;
    private IpcrV2Record $record;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-20');
        $this->period = IPCRRatingPeriod::create([
            'label' => 'Jan–Jun 2026', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-06-30', 'progress_cadence' => 'off',
        ]);
        $this->chief = User::factory()->create();
        $this->chief->roles()->attach(Role::firstOrCreate(['name' => 'DivisionChief'])->id);
        $div = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'division_chief_id' => $this->chief->id]);
        $this->employee = User::factory()->create(['division_id' => $div->id]);
        $this->record = IpcrV2Record::create([
            'user_id' => $this->employee->id, 'rating_period_id' => $this->period->id,
            'status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED, 'target_approved_at' => '2026-01-15',
        ]);
    }

    private function row(): array
    {
        return app(IpcrV2MonitoringService::class)->rows($this->chief, ['period_id' => $this->period->id])->first();
    }

    /** Raw rows for other modules' tables; FK checks are off only while seeding these fixtures. */
    private function fixtures(callable $fn): void
    {
        Schema::disableForeignKeyConstraints();
        $fn();
        Schema::enableForeignKeyConstraints();
    }

    private function entry(int $userId, string $when, array $q = [3, 4, 5]): int
    {
        return DB::table('submission_rating_entries')->insertGetId([
            'report_id' => 1, 'user_id' => $userId, 'submitted_at' => $when, 'quality' => $q[0], 'efficiency' => $q[1], 'timeliness' => $q[2],
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_tagged_submission_counts_as_activity_and_untagged_ones_do_not(): void
    {
        $item = IpcrV2CoreItem::create(['ipcr_v2_id' => $this->record->id, 'label' => 'Teach', 'weight_percent' => 50]);
        $this->assertSame('high', $this->row()['attention']); // nothing anywhere, 53% elapsed

        $this->fixtures(function () use ($item) {
            $this->entry($this->employee->id, '2026-03-18 10:00:00'); // untagged
        });
        $this->assertSame(0, $this->row()['activity']);

        $this->fixtures(function () use ($item) {
            $id = $this->entry($this->employee->id, '2026-03-17 10:00:00');
            DB::table('submission_rating_ipcr_tags')->insert(['entry_id' => $id, 'ipcr_v2_id' => $this->record->id, 'item_type' => 'core', 'item_id' => $item->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $row = $this->row();

        $this->assertSame(1, $row['submissions']);
        $this->assertSame(1, $row['activity']);
        $this->assertSame(1, $row['items_with_entries']);
        $this->assertSame('2026-03-17', $row['last_activity']);
        $this->assertSame(0, $row['entries']); // the diary itself is untouched
        $this->assertSame('ok', $row['attention']);
    }

    private function committeeItem(): IpcrV2SupportItem
    {
        $fn = EmployeeFunction::create([
            'user_id' => $this->employee->id, 'function_type' => 'support', 'source_type' => 'manual',
            'label' => 'Committee: Research', 'sync_source_key' => 'committee_assignment:77',
        ]);
        $this->fixtures(function () {
            DB::table('faculty_committee_assignments')->insert([
                'id' => 77, 'user_id' => $this->employee->id, 'school_year_id' => 1, 'academic_term_id' => 1,
                'committee_id' => 5, 'committee_name' => 'Research Committee', 'role' => 'member', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return IpcrV2SupportItem::create(['ipcr_v2_id' => $this->record->id, 'employee_function_id' => $fn->id, 'label' => 'Committee: Research']);
    }

    private function boardPost(int $userId, string $when, bool $accomplishment = true, int $taskId = null): void
    {
        $taskId ??= $this->task('working_on_it', '2026-04-30')->id;
        $u = CommitteeTaskUpdate::create(['committee_task_id' => $taskId, 'user_id' => $userId, 'body' => 'did it', 'is_accomplishment' => $accomplishment]);
        $u->forceFill(['created_at' => $when, 'updated_at' => $when])->save();
    }

    private function task(string $status, ?string $due): CommitteeTask
    {
        $t = null;
        $this->fixtures(function () use (&$t, $status, $due) {
            $t = CommitteeTask::create(['committee_id' => 5, 'title' => 'Task', 'status' => $status, 'due_date' => $due, 'created_by' => $this->chief->id]);
            DB::table('committee_task_user')->insert(['committee_task_id' => $t->id, 'user_id' => $this->employee->id]);
        });

        return $t;
    }

    public function test_committee_board_posts_count_for_the_committee_item_inside_the_period_only(): void
    {
        $item = $this->committeeItem();
        $other = User::factory()->create();
        $taskId = $this->task('working_on_it', '2026-04-30')->id;

        $this->fixtures(function () use ($taskId, $other) {
            $this->boardPost($this->employee->id, '2026-03-10 09:00:00', true, $taskId);   // counts
            $this->boardPost($this->employee->id, '2025-12-01 09:00:00', true, $taskId);   // before the period
            $this->boardPost($this->employee->id, '2026-03-11 09:00:00', false, $taskId);  // a plain note, not an accomplishment
            $this->boardPost($other->id, '2026-03-12 09:00:00', true, $taskId);            // someone else's post
        });

        $row = $this->row();

        $this->assertSame(1, $row['committee_posts']);
        $this->assertSame(1, $row['activity']);
        $this->assertSame('2026-03-10', $row['last_activity']);
        $this->assertSame(1, $row['items_with_entries']);
        $this->assertSame($item->id, $this->record->supportItems()->first()->id);
    }

    public function test_the_trail_carries_submission_averages_and_the_committee_progress_line(): void
    {
        $core = IpcrV2CoreItem::create(['ipcr_v2_id' => $this->record->id, 'label' => 'Teach', 'weight_percent' => 50]);
        $item = $this->committeeItem();
        $this->task('done', '2026-02-01');
        $this->task('working_on_it', '2026-03-01'); // overdue on 03-20
        $this->task('working_on_it', '2026-05-01');
        $this->fixtures(function () use ($core) {
            foreach ([[3, 4, 5], [5, 4, 3]] as $i => $q) {
                $id = $this->entry($this->employee->id, '2026-03-0' . ($i + 1) . ' 10:00:00', $q);
                DB::table('submission_rating_ipcr_tags')->insert(['entry_id' => $id, 'ipcr_v2_id' => $this->record->id, 'item_type' => 'core', 'item_id' => $core->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $trail = app(IpcrV2TrailService::class)->forRecord($this->record->fresh(), $this->chief)['items'];
        $byKey = collect($trail)->keyBy('key');

        $this->assertSame(2, $byKey['core:' . $core->id]['submissions']['count']);
        $this->assertEquals(4.0, $byKey['core:' . $core->id]['submissions']['avg']['quality']);
        $this->assertNull($byKey['core:' . $core->id]['committee']);

        $c = $byKey['support:' . $item->id]['committee'];
        $this->assertSame('Research Committee', $c['name']);
        $this->assertSame(['total' => 3, 'done' => 1, 'overdue' => 1], $c['tasks']);
    }
}
