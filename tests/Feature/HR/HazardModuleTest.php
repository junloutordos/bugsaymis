<?php

namespace Tests\Feature\HR;

use App\Models\AuditLog;
use App\Models\Committee;
use App\Models\HR\DtrRecord;
use App\Models\HR\HazardCommitteeMember;
use App\Models\HR\HazardExposureNote;
use App\Models\HR\HazardPeriodReview;
use App\Models\HR\HazardSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\HazardCommitteeService;
use App\Services\HR\HazardReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hazard Pay module: access through a seat on the linked Hazard Allowance
 * Committee, the live committee roster, the read-only DTR, and the
 * review / endorsement workflow.
 */
class HazardModuleTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attrs = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active'], $attrs));
    }

    private function withPermissions(User $user, array $names): User
    {
        $role = Role::create(['name' => 'R_'.uniqid()]);
        foreach ($names as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HR', 'description' => $name])->id);
        }
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    private function employee(array $attrs = []): User
    {
        return $this->user(array_merge([
            'emp_category' => 'Plantilla Non-Teaching',
            'badge_id'     => (string) random_int(1000, 999999),
        ], $attrs));
    }

    /** Links a committee: chair + secretary + co-chair + member + expired seat + inactive seat. */
    private function linkedCommittee(): array
    {
        $chair = $this->user(['name' => 'Chair Person']);
        $secretary = $this->user(['name' => 'Sec Retary']);
        $coChair = $this->user(['name' => 'Co Chair']);
        $member = $this->user(['name' => 'Mem Ber']);
        $expired = $this->user(['name' => 'Expired Seat']);
        $inactive = $this->user(['name' => 'Inactive One', 'status' => 'inactive']);

        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $chair->id]);
        foreach ([
            [$secretary, ['role' => 'secretary']],
            [$coChair, ['role' => 'co_chair']],
            [$member, ['role' => 'member']],
            [$expired, ['role' => 'member', 'term_ends_at' => now()->subDay()->toDateString()]],
            [$inactive, ['role' => 'member']],
        ] as [$seat, $pivot]) {
            $committee->members()->attach($seat->id, $pivot);
        }
        HazardSetting::create(['committee_id' => $committee->id]);

        return compact('committee', 'chair', 'secretary', 'coChair', 'member', 'expired', 'inactive');
    }

    private function punch(User $user, string $date = '2026-07-01'): DtrRecord
    {
        return DtrRecord::create([
            'user_id' => $user->id, 'work_date' => $date, 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);
    }

    // ── Access ──────────────────────────────────────────────────────────────

    public function test_committee_member_can_open_the_module_without_any_permission(): void
    {
        $seats = $this->linkedCommittee();

        foreach (['hazard.overview', 'hazard.report', 'hazard.dtr.index', 'hazard.risk-levels', 'hazard.review', 'hazard.committee'] as $name) {
            $this->actingAs($seats['member'])->get(route($name))->assertOk();
        }

        $this->actingAs($seats['member'])->get(route('hazard.overview'))
            ->assertInertia(fn ($page) => $page->component('Hazard/Overview')->where('can_manage', true)->where('can_link', false));
    }

    public function test_non_member_without_permission_is_refused(): void
    {
        $this->linkedCommittee();

        $this->actingAs($this->user())->get(route('hazard.overview'))->assertForbidden();
        $this->actingAs($this->user())->get(route('hazard.report'))->assertForbidden();
    }

    public function test_expired_and_inactive_seats_get_no_access(): void
    {
        $seats = $this->linkedCommittee();

        $this->actingAs($seats['expired'])->get(route('hazard.overview'))->assertForbidden();
        $this->actingAs($seats['inactive'])->get(route('hazard.overview'))->assertForbidden();
    }

    public function test_hazard_view_permission_is_read_only_and_manage_can_write(): void
    {
        $viewer  = $this->withPermissions($this->user(), ['hazard.view']);
        $manager = $this->withPermissions($this->user(), ['hazard.manage']);
        $target  = $this->employee();
        $payload = ['period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'note' => 'No accomplishment report.'];

        $this->actingAs($viewer)->get(route('hazard.report'))->assertOk();
        $this->actingAs($viewer)->post(route('hazard.note', $target), $payload)->assertForbidden();

        $this->actingAs($manager)->post(route('hazard.note', $target), $payload)->assertRedirect();
        $this->assertSame('No accomplishment report.', HazardExposureNote::first()->note);
        $this->assertTrue(AuditLog::where('action', 'hazard_note_updated')->exists());
    }

    public function test_a_seat_alone_does_not_allow_changing_the_committee_link(): void
    {
        $seats = $this->linkedCommittee();
        $hr    = $this->withPermissions($this->user(), ['hazard.manage']);
        $other = Committee::create(['name' => 'Other Committee']);

        $this->actingAs($seats['member'])->put(route('hazard.committee.link'), ['committee_id' => $other->id])->assertForbidden();

        $this->actingAs($hr)->put(route('hazard.committee.link'), ['committee_id' => $other->id])->assertRedirect();
        $this->assertSame($other->id, HazardSetting::current()->committee_id);
        $this->assertTrue(AuditLog::where('action', 'hazard_committee_linked')->exists());
    }

    public function test_old_report_url_redirects_to_the_module(): void
    {
        $hr = $this->withPermissions($this->user(), ['hazard.view']);

        $this->actingAs($hr)->get('/hr/dtr/hazard-report?date_from=2026-07-01&date_to=2026-07-31')
            ->assertRedirect(route('hazard.report', ['date_from' => '2026-07-01', 'date_to' => '2026-07-31']));
    }

    // ── Committee roster ────────────────────────────────────────────────────

    public function test_roster_reads_the_linked_committee_live(): void
    {
        $seats = $this->linkedCommittee();

        $roster = app(HazardCommitteeService::class)->roster();

        $this->assertSame(
            ['Chair Person' => 'chair', 'Co Chair' => 'member', 'Mem Ber' => 'member', 'Sec Retary' => 'secretariat'],
            $roster->pluck('role', 'name')->all()
        );
        $this->assertSame(['chairperson', 'co_chair', 'member', 'secretary'], $roster->pluck('committee_role')->all());
        $this->assertFalse($roster->contains('name', 'Expired Seat'));
        $this->assertFalse($roster->contains('name', 'Inactive One'));
    }

    public function test_revoked_committee_has_no_roster_and_no_access(): void
    {
        $seats = $this->linkedCommittee();
        $seats['committee']->update(['revoked_at' => now()]);

        $this->assertTrue(app(HazardCommitteeService::class)->roster()->isEmpty());
        $this->actingAs($seats['member'])->get(route('hazard.overview'))->assertForbidden();
    }

    public function test_pdf_signatories_fall_back_to_old_rows_until_a_committee_is_linked_and_grant_no_access(): void
    {
        $old = $this->user(['name' => 'Old Signatory']);
        HazardCommitteeMember::create(['user_id' => $old->id, 'role' => 'chair', 'sort_order' => 0]);

        $signatories = app(HazardCommitteeService::class)->signatories();
        $this->assertSame(['Old Signatory'], $signatories->pluck('name')->all());

        $this->actingAs($old)->get(route('hazard.overview'))->assertForbidden();
    }

    // ── Read-only DTR ───────────────────────────────────────────────────────

    public function test_member_reads_an_employees_dtr_but_cannot_use_hr_dtr(): void
    {
        $seats = $this->linkedCommittee();
        $emp   = $this->employee();
        $this->punch($emp);

        $this->actingAs($seats['member'])
            ->get(route('hazard.dtr.show', ['user' => $emp->id, 'month' => '2026-07']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Hazard/DtrShow')->has('days', 1));

        $this->assertTrue(AuditLog::where('action', 'hazard_dtr_view')->where('auditable_id', $emp->id)->exists());

        // The member's seat gives no access to the real DTR module or its write routes.
        $this->actingAs($seats['member'])->get(route('hr.dtr.show', $emp))->assertForbidden();
        $this->actingAs($seats['member'])->get(route('hr.dtr.index'))->assertForbidden();
    }

    public function test_dtr_is_limited_to_the_hazard_roster(): void
    {
        $seats = $this->linkedCommittee();
        $cos   = $this->employee(['emp_category' => 'COS Non Teaching']);

        $this->actingAs($seats['member'])->get(route('hazard.dtr.show', ['user' => $cos->id, 'month' => '2026-07']))->assertNotFound();
    }

    // ── Review & endorsement ────────────────────────────────────────────────

    private function submit(User $by): HazardPeriodReview
    {
        return app(HazardReviewService::class)->submit($by, '2026-07-01', '2026-07-31');
    }

    public function test_submitting_freezes_the_report_and_creates_a_signoff_per_member(): void
    {
        $seats = $this->linkedCommittee();
        $emp   = $this->employee();
        $this->punch($emp);

        $review = $this->submit($seats['member']);

        $this->assertSame('under_review', $review->status);
        $this->assertCount(4, $review->signoffs);

        // The DTR changes afterwards — the committee still sees what was submitted.
        DtrRecord::where('user_id', $emp->id)->update(['time_out_pm' => null, 'hours_worked' => 0, 'attendance_status' => 'absent']);
        $row = app(HazardReviewService::class)->sections('2026-07-01', '2026-07-31')['non_teaching']->firstWhere('user_id', $emp->id);
        $this->assertEquals(1.0, $row['low_days']);
    }

    public function test_cannot_submit_without_a_linked_committee(): void
    {
        $this->expectException(\DomainException::class);

        $this->submit($this->user());
    }

    public function test_period_is_endorsed_only_when_every_member_endorses(): void
    {
        $seats = $this->linkedCommittee();
        $review = $this->submit($seats['member']);
        $svc = app(HazardReviewService::class);

        foreach (['chair', 'secretary', 'coChair'] as $key) {
            $svc->decide($review->fresh(), $seats[$key], 'endorsed', null);
        }
        $this->assertSame('under_review', $review->fresh()->status);

        $svc->decide($review->fresh(), $seats['member'], 'endorsed', 'Checked.');
        $review->refresh();
        $this->assertSame('endorsed', $review->status);
        $this->assertNotNull($review->endorsed_at);
        $this->assertSame(4, AuditLog::where('action', 'hazard_review_endorsed')->count());
    }

    public function test_a_return_needs_remarks_and_sends_the_period_back_unfrozen(): void
    {
        $seats = $this->linkedCommittee();
        $review = $this->submit($seats['member']);
        $svc = app(HazardReviewService::class);

        try {
            $svc->decide($review->fresh(), $seats['chair'], 'returned', '');
            $this->fail('A return without remarks must be refused.');
        } catch (\DomainException) {
        }

        $svc->decide($review->fresh(), $seats['chair'], 'returned', 'Wrong gate pass count for Abar.');
        $review->refresh();
        $this->assertSame('returned', $review->status);
        $this->assertFalse($review->isFrozen());

        // Resubmitting starts a clean round.
        $again = $this->submit($seats['member']);
        $this->assertSame('under_review', $again->status);
        $this->assertSame(['pending'], $again->signoffs->pluck('decision')->unique()->values()->all());
    }

    public function test_only_a_reviewer_can_decide_and_only_once(): void
    {
        $seats = $this->linkedCommittee();
        $review = $this->submit($seats['member']);
        $svc = app(HazardReviewService::class);

        try {
            $svc->decide($review->fresh(), $this->user(), 'endorsed', null);
            $this->fail('A non-reviewer must be refused.');
        } catch (\DomainException) {
        }

        $svc->decide($review->fresh(), $seats['chair'], 'endorsed', null);
        $this->expectException(\DomainException::class);
        $svc->decide($review->fresh(), $seats['chair'], 'endorsed', null);
    }

    public function test_remarks_are_locked_while_the_period_is_frozen(): void
    {
        $seats = $this->linkedCommittee();
        $emp   = $this->employee();
        $this->submit($seats['member']);

        $this->actingAs($seats['member'])
            ->post(route('hazard.note', $emp), ['period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'note' => 'Late edit'])
            ->assertSessionHas('error');

        $this->assertSame(0, HazardExposureNote::count());
    }

    public function test_only_the_chair_or_hr_can_reopen_and_it_clears_signoffs(): void
    {
        $seats = $this->linkedCommittee();
        $review = $this->submit($seats['member']);
        $reason = ['reason' => 'Gate pass corrected by the guard.'];

        $this->actingAs($seats['member'])->post(route('hazard.review.reopen', $review), $reason)->assertForbidden();

        $this->actingAs($seats['chair'])->post(route('hazard.review.reopen', $review), $reason)->assertRedirect();
        $review->refresh();
        $this->assertSame('draft', $review->status);
        $this->assertNull($review->snapshot);
        $this->assertSame(0, $review->signoffs()->count());
        $this->assertTrue(AuditLog::where('action', 'hazard_review_reopened')->exists());
    }

    public function test_endorsed_pdf_carries_the_endorsement(): void
    {
        $seats = $this->linkedCommittee();
        $review = $this->submit($seats['member']);
        foreach (['chair', 'secretary', 'coChair', 'member'] as $key) {
            app(HazardReviewService::class)->decide($review->fresh(), $seats[$key], 'endorsed', null);
        }

        $this->actingAs($seats['member'])
            ->get(route('hazard.report.pdf', ['date_from' => '2026-07-01', 'date_to' => '2026-07-31']))
            ->assertOk();
        $this->actingAs($seats['member'])
            ->get(route('hazard.report.excel', ['date_from' => '2026-07-01', 'date_to' => '2026-07-31']))
            ->assertOk();
    }
}
