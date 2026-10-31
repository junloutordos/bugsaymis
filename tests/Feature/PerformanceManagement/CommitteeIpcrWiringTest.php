<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Committee;
use App\Models\CommitteeTask;
use App\Models\EmployeeFunction;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\FacultyLoading\CommitteeRosterService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PerformanceManagement\CommitteeIpcrSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Committee -> Employee Function -> IPCR V2: load double-count, lifecycle, rating authority and evidence. */
class CommitteeIpcrWiringTest extends TestCase
{
    use RefreshDatabase;

    private AcademicTerm $term;
    private IPCRRatingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);
        $this->term = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Sem 1', 'term_type' => '1st_semester', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2026-12-31']);
        $this->period = IPCRRatingPeriod::create(['label' => 'FY2026-2', 'year' => 2026, 'semester' => 2, 'status' => 'open', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2026-12-31']);
    }

    private function user(array $perms = []): User
    {
        $u = User::factory()->create(['email_verified_at' => now(), 'account_type' => 'employee']);
        if ($perms) {
            $role = Role::create(['name' => 'R' . uniqid()]);
            foreach ($perms as $p) {
                $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p])->id);
            }
            $u->roles()->attach($role->id);
        }

        return $u;
    }

    /** chair + member on a committee with load units, seated through the real roster service. */
    private function seated(array $committee = []): array
    {
        $chair = $this->user(); $member = $this->user();
        $c = Committee::create($committee + ['name' => 'Awards Committee', 'head_id' => $chair->id, 'chairperson_load_units' => 1, 'member_load_units' => 0.5]);
        $c->members()->attach($member->id, ['role' => 'member']);
        app(CommitteeRosterService::class)->reconcileCurrentTerm($c);

        return [$c, $chair, $member];
    }

    private function seat(Committee $c, User $u): FacultyCommitteeAssignment
    {
        return FacultyCommitteeAssignment::where('committee_id', $c->id)->where('user_id', $u->id)->firstOrFail();
    }

    // ── C1: committee units are counted once ─────────────────────────────────

    public function test_committee_load_is_not_counted_twice_in_the_core_weights(): void
    {
        [$c, , $member] = $this->seated();
        $seat = $this->seat($c, $member);
        $this->assertNotNull($seat->load_assignment_id);                       // the mirrored load row exists
        app(CommitteeIpcrSyncService::class)->syncForUser($member);

        $this->assertSame(0, EmployeeFunction::where('user_id', $member->id)->where('label', 'Committee Load')->count());
        $core = EmployeeFunction::where('user_id', $member->id)->core()->get();
        $this->assertCount(1, $core);                                         // only committee_assignment:<id>
        $this->assertSame('committee_assignment:' . $seat->id, $core->first()->sync_source_key);
        $this->assertEqualsWithDelta(100.0, (float) $core->sum('weight_percent'), 0.01);
    }

    // ── C2: revoke / amend clean up load and IPCR items ──────────────────────

    public function test_revoking_a_committee_removes_load_and_the_members_ipcr_item(): void
    {
        [$c, , $member] = $this->seated();
        $admin = $this->user(['committees.manage']);
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id]);
        app(CommitteeIpcrSyncService::class)->syncForUser($member);
        $this->assertSame(1, $record->coreItems()->count() + $record->supportItems()->count());
        $laId = $this->seat($c, $member)->load_assignment_id;

        $this->actingAs($admin)->post(route('pm-committees.catalog.revoke', $c->id), ['revocation_reason' => 'Done'])->assertRedirect();

        $this->assertSame('inactive', $this->seat($c, $member)->status);
        $this->assertNull(LoadAssignment::find($laId));
        $this->assertSame(0, $record->coreItems()->count() + $record->supportItems()->count());
    }

    public function test_an_item_that_already_has_an_accomplishment_survives_a_revoke(): void
    {
        [$c, , $member] = $this->seated(['chairperson_load_units' => 0, 'member_load_units' => 0]);
        $admin = $this->user(['committees.manage']);
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id]);
        app(CommitteeIpcrSyncService::class)->syncForUser($member);
        $record->supportItems()->first()->update(['actual_accomplishment' => 'Real work']);

        $this->actingAs($admin)->post(route('pm-committees.catalog.revoke', $c->id))->assertRedirect();

        $this->assertSame(1, $record->supportItems()->count());
    }

    // ── C4: a weights problem never fails the roster save ────────────────────

    public function test_ipcr_weight_errors_do_not_abort_a_roster_save(): void
    {
        [$c, , $member] = $this->seated();
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id]);
        // An existing manual Core function whose weight breaks the 100% rule once the committee row is added.
        EmployeeFunction::create(['user_id' => $member->id, 'function_type' => 'core', 'label' => 'Manual', 'weight_percent' => 100, 'source_type' => 'manual']);

        $admin = $this->user(['committees.manage']);
        $newbie = $this->user();
        $this->actingAs($admin)->post(route('pm-committees.members.store', $c->id), ['user_id' => $newbie->id, 'role' => 'member'])->assertRedirect();

        $this->assertSame('active', $this->seat($c, $newbie)->status);          // roster change stood
        $this->actingAs($admin)->get(route('pm-committees.show', $c->id))->assertOk();
    }

    // ── C5: seat expiry ──────────────────────────────────────────────────────

    public function test_expired_member_terms_and_ended_seasons_end_the_seat_and_prune_the_ipcr(): void
    {
        [$c, $chair, $member] = $this->seated();
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id]);
        app(CommitteeIpcrSyncService::class)->syncForUser($member);
        $this->assertSame('active', $this->seat($c, $member)->status);

        $c->members()->updateExistingPivot($member->id, ['term_ends_at' => now()->subDay()->toDateString()]);
        Artisan::call('committees:expire-seats');

        $this->assertSame('inactive', $this->seat($c, $member)->status);
        $this->assertSame('active', $this->seat($c, $chair)->status);          // the chair is not on a term
        $this->assertSame(0, $record->coreItems()->count() + $record->supportItems()->count());

        // a later reconcile (any roster edit) must not bring the expired member back
        app(CommitteeRosterService::class)->reconcileCurrentTerm($c->fresh());
        $this->assertSame('inactive', $this->seat($c, $member)->status);
    }

    public function test_a_seasonal_committee_holds_no_seats_outside_its_season(): void
    {
        [$c, $chair] = $this->seated(['scope_type' => 'seasonal', 'season_starts_at' => now()->subDays(30)->toDateString(), 'season_ends_at' => now()->addDays(30)->toDateString()]);
        $this->assertSame('active', $this->seat($c, $chair)->status);

        $c->update(['season_ends_at' => now()->subDay()->toDateString()]);
        Artisan::call('committees:expire-seats');

        $this->assertSame(0, FacultyCommitteeAssignment::where('committee_id', $c->id)->where('status', 'active')->count());
    }

    public function test_a_member_whose_term_starts_later_is_seated_only_from_that_day(): void
    {
        $chair = $this->user(); $future = $this->user();
        $c = Committee::create(['name' => 'Future Committee', 'head_id' => $chair->id, 'chairperson_load_units' => 0, 'member_load_units' => 0]);
        $c->members()->attach($future->id, ['role' => 'member', 'term_starts_at' => now()->addDays(10)->toDateString()]);
        app(CommitteeRosterService::class)->reconcileCurrentTerm($c);

        $this->assertSame(0, FacultyCommitteeAssignment::where('committee_id', $c->id)->where('user_id', $future->id)->count());

        $c->members()->updateExistingPivot($future->id, ['term_starts_at' => now()->subDay()->toDateString()]);
        Artisan::call('committees:expire-seats');
        $this->assertSame('active', $this->seat($c, $future)->status);
    }

    // ── C7: term <-> rating period ───────────────────────────────────────────

    public function test_a_term_maps_to_the_rating_period_whose_dates_overlap_it(): void
    {
        $older = IPCRRatingPeriod::create(['label' => 'FY2026-1', 'year' => 2026, 'semester' => 1, 'status' => 'open', 'is_current' => false, 'start_date' => '2026-01-01', 'end_date' => '2026-05-31']);
        $sy = SchoolYear::create(['name' => '2025-2026', 'is_current' => false, 'start_date' => '2025-06-01', 'end_date' => '2026-03-31']);
        $pastTerm = AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Sem 2', 'term_type' => '2nd_semester', 'is_current' => false, 'start_date' => '2026-01-05', 'end_date' => '2026-05-20']);

        $this->assertSame($older->id, IPCRRatingPeriod::forTerm($pastTerm)->id);
        $this->assertSame($this->period->id, IPCRRatingPeriod::forTerm($this->term)->id);
        $this->assertContains($this->term->id, $this->period->termIds());
        $this->assertNotContains($pastTerm->id, $this->period->termIds());
    }

    // ── C8 / C3: rating authority and no overwriting ─────────────────────────

    private function ratingSetup(): array
    {
        [$c, $chair, $member] = $this->seated(['chairperson_load_units' => 0, 'member_load_units' => 0]);
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id, 'status' => IpcrV2WorkflowService::STATUS_FOR_RATING]);
        app(CommitteeIpcrSyncService::class)->syncForUser($member);
        $item = $record->supportItems()->firstOrFail();
        $item->update(['actual_accomplishment' => 'My own words', 'mov_link' => 'https://drive.google.com/m']);

        return [$c, $chair, $member, $record, $item, $this->seat($c, $member)];
    }

    private const RATING = ['quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 4];

    public function test_the_chair_rates_with_remarks_and_the_members_text_is_untouched(): void
    {
        [, $chair, , , $item, $seat] = $this->ratingSetup();

        $this->actingAs($chair)->post(route('pm-committees.rate', $seat->id), ['support_item_id' => $item->id, 'remarks' => 'Well done'] + self::RATING)->assertRedirect();

        $item->refresh();
        $this->assertSame('Well done', $item->chair_remarks);
        $this->assertSame($chair->id, (int) $item->chair_rated_by);
        $this->assertSame('My own words', $item->actual_accomplishment);
        $this->assertSame('https://drive.google.com/m', $item->mov_link);
    }

    public function test_nobody_rates_their_own_seat_and_non_chairs_cannot_rate(): void
    {
        [$c, $chair, $member, , $item, $seat] = $this->ratingSetup();
        $chairSeat = $this->seat($c, $chair);
        $chairItem = null;

        $this->actingAs($member)->post(route('pm-committees.rate', $seat->id), ['support_item_id' => $item->id] + self::RATING)->assertForbidden();
        $admin = $this->user(['faculty_loading.manage']);
        $admin2 = $this->user();
        $this->actingAs($admin2)->post(route('pm-committees.rate', $seat->id), ['support_item_id' => $item->id] + self::RATING)->assertForbidden();

        // the chair cannot rate their own seat either, even as a faculty-loading admin
        $chair->roles()->attach(Role::create(['name' => 'FLM'])->id);
        Role::where('name', 'FLM')->first()->permissions()->attach(Permission::firstOrCreate(['name' => 'faculty_loading.manage'], ['module' => 'T', 'description' => 'x'])->id);
        $this->actingAs($chair)->post(route('pm-committees.rate', $chairSeat->id), ['support_item_id' => 1] + self::RATING)->assertForbidden();
    }

    public function test_rating_is_closed_once_the_supervisor_has_rated_and_the_item_must_belong_to_the_seat(): void
    {
        [, $chair, , $record, $item, $seat] = $this->ratingSetup();

        $this->actingAs($chair)->post(route('pm-committees.rate', $seat->id), ['support_item_id' => 999999] + self::RATING)->assertSessionHasErrors('support_item_id');

        $record->update(['status' => IpcrV2WorkflowService::STATUS_RATED]);
        $this->actingAs($chair)->post(route('pm-committees.rate', $seat->id), ['support_item_id' => $item->id] + self::RATING)->assertSessionHasErrors('status');
        $this->assertNull($item->fresh()->row_average);
    }

    public function test_the_evidence_endpoint_is_for_the_chair_or_the_member_and_lists_board_posts_and_the_members_text(): void
    {
        [$c, $chair, $member, , $item, $seat] = $this->ratingSetup();
        $task = CommitteeTask::create(['committee_id' => $c->id, 'title' => 'Plan', 'status' => 'done', 'priority' => 'medium', 'created_by' => $chair->id]);
        $task->updates()->create(['user_id' => $member->id, 'body' => 'Posted result', 'is_accomplishment' => true, 'mov_link' => 'https://drive.google.com/e']);

        $this->actingAs($chair)->getJson(route('pm-committees.assignments.evidence', $seat->id))->assertOk()
            ->assertJsonPath('item.actual_accomplishment', 'My own words')
            ->assertJsonPath('board_updates.0.body', 'Posted result');
        $this->actingAs($member)->getJson(route('pm-committees.assignments.evidence', $seat->id))->assertOk();
        $this->actingAs($this->user())->getJson(route('pm-committees.assignments.evidence', $seat->id))->assertForbidden();
    }

    // ── C11: the assignment form no longer rewrites the committee-wide tag ────

    public function test_the_assignment_form_tags_only_that_members_seat(): void
    {
        [$c, , $member] = $this->seated();
        $outcome = \App\Models\AgencyOutcome::create(['outcome' => 'x']);
        $indicator = \App\Models\PerformanceIndicator::create(['agency_outcome_id' => $outcome->id, 'description' => 'x']);
        $plan = \App\Models\WorkDistributionPlan::create(['performance_indicator_id' => $indicator->id, 'success_indicator' => 'Indicator A']);
        $other = $this->user();
        $c->workDistributionPlans()->sync([]);

        $fl = $this->user(['faculty_loading.manage']);
        $this->actingAs($fl)->post(route('pm-committees.store'), [
            'user_id' => $other->id, 'school_year_id' => $this->term->school_year_id, 'academic_term_id' => $this->term->id,
            'committee_id' => $c->id, 'committee_name' => $c->name, 'role' => 'member', 'load_units' => 0.5, 'plan_ids' => [$plan->id],
        ])->assertRedirect();

        $this->assertSame(0, $c->workDistributionPlans()->count());              // committee tag untouched
        $this->assertSame([$plan->id], $this->seat($c, $other)->workDistributionPlans()->pluck('work_distribution_plans.id')->all());
    }

    // ── audit command ────────────────────────────────────────────────────────

    public function test_the_drift_audit_flags_a_missing_item_and_fix_resyncs_it(): void
    {
        [$c, , $member] = $this->seated(['chairperson_load_units' => 0, 'member_load_units' => 0]);
        $record = IpcrV2Record::create(['user_id' => $member->id, 'rating_period_id' => $this->period->id]);

        Artisan::call('committees:audit-ipcr');
        $this->assertStringContainsString('MISSING', Artisan::output());

        Artisan::call('committees:audit-ipcr', ['--fix' => true]);
        $this->assertSame(1, $record->supportItems()->count());
        Artisan::call('committees:audit-ipcr');
        $this->assertStringNotContainsString('MISSING', Artisan::output());
    }
}
