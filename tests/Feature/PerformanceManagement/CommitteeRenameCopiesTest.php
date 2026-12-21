<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Committee;
use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRRatingPeriod;
use App\Models\Role;
use App\Models\User;
use App\Services\FacultyLoading\CommitteeRosterService;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Seats keep their own copy of a committee's name; renaming the committee must reach them and the IPCR labels. */
class CommitteeRenameCopiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);
        AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Sem 1', 'term_type' => '1st_semester', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2026-12-31']);
        IPCRRatingPeriod::create(['label' => 'FY2026-2', 'year' => 2026, 'semester' => 2, 'status' => 'open', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2026-12-31']);
    }

    /** a committee with load units and one seated member, made under its old (all caps) name */
    private function seated(): array
    {
        $member = User::factory()->create(['email_verified_at' => now(), 'account_type' => 'employee']);
        $chair = User::factory()->create(['email_verified_at' => now(), 'account_type' => 'employee']);
        $c = Committee::create(['name' => 'Awards Committee', 'head_id' => $chair->id, 'chairperson_load_units' => 1, 'member_load_units' => 0.5]);
        $c->members()->attach($member->id, ['role' => 'member']);
        app(CommitteeRosterService::class)->reconcileCurrentTerm($c);
        // Make the stored copies look like they did before the rename (all caps).
        DB::table('committees')->where('id', $c->id)->update(['name' => 'AWARDS COMMITTEE']);
        FacultyCommitteeAssignment::where('committee_id', $c->id)->update(['committee_name' => 'AWARDS COMMITTEE']);
        $seat = FacultyCommitteeAssignment::where('committee_id', $c->id)->where('user_id', $member->id)->firstOrFail();
        LoadAssignment::where('id', $seat->load_assignment_id)->update(['description' => 'AWARDS COMMITTEE (member)']);
        EmployeeFunction::where('user_id', $member->id)->where('sync_source_key', 'committee_assignment:'.$seat->id)->update(['label' => 'AWARDS COMMITTEE']);

        return [$c->fresh(), $member, $seat->fresh()];
    }

    public function test_refreshing_copies_updates_the_seat_its_load_line_and_the_ipcr_label(): void
    {
        [$c, $member, $seat] = $this->seated();
        $c->update(['name' => 'Awards Committee']);

        $this->assertGreaterThanOrEqual(1, app(CommitteeRosterService::class)->refreshNameCopies($c->id, $c->name));
        app(CommitteeIpcrSyncService::class)->syncForCommittee($c->id);

        $this->assertSame('Awards Committee', $seat->fresh()->committee_name);
        $this->assertSame('Awards Committee (member)', LoadAssignment::find($seat->load_assignment_id)->description);
        $this->assertSame('Awards Committee', EmployeeFunction::where('user_id', $member->id)->where('sync_source_key', 'committee_assignment:'.$seat->id)->value('label'));
    }

    public function test_renaming_through_the_committee_form_does_the_same(): void
    {
        [$c, $member, $seat] = $this->seated();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->actingAs($admin)->put(route('pm-committees.catalog.update', $c->id), [
            'name' => 'AWARDS AND RECOGNITION COMMITTEE', 'head_id' => $c->head_id,
            'member_ids' => [$member->id], 'member_roles' => [$member->id => 'member'],
            'chairperson_load_units' => 1, 'member_load_units' => 0.5,
        ])->assertRedirect();

        $this->assertSame('Awards and Recognition Committee', $seat->fresh()->committee_name);
        $this->assertSame('Awards and Recognition Committee (member)', LoadAssignment::find($seat->load_assignment_id)->description);
    }

    public function test_a_hand_edited_function_row_keeps_its_own_label(): void
    {
        [$c, $member, $seat] = $this->seated();
        // somebody edited the row on the Employee Functions page: its source type changed, its key did not
        EmployeeFunction::where('user_id', $member->id)->where('sync_source_key', 'committee_assignment:'.$seat->id)
            ->update(['source_type' => 'manual', 'label' => 'My own wording']);
        $c->update(['name' => 'Awards Committee']);

        app(CommitteeRosterService::class)->refreshNameCopies($c->id, $c->name);
        app(CommitteeIpcrSyncService::class)->syncForCommittee($c->id);

        $this->assertSame('My own wording', EmployeeFunction::where('user_id', $member->id)->where('sync_source_key', 'committee_assignment:'.$seat->id)->value('label'));
    }

    public function test_the_backfill_command_fixes_seat_copies_too(): void
    {
        Storage::fake('s3');
        [$c, $member, $seat] = $this->seated();

        $this->artisan('committees:fix-name-case', ['--apply' => true])->assertSuccessful();

        $this->assertSame('Awards Committee', DB::table('committees')->where('id', $c->id)->value('name'));
        $this->assertSame('Awards Committee', $seat->fresh()->committee_name);
        $this->assertSame('Awards Committee', EmployeeFunction::where('user_id', $member->id)->where('sync_source_key', 'committee_assignment:'.$seat->id)->value('label'));
    }
}
