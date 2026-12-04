<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalInboxService;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalInboxTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $acidaa;
    private User $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->acidaa = $this->makeAcidaa();
        $this->cid = $this->cidChief();
    }

    private function submitted(?User $teacher = null, int $q = 1): Approval
    {
        $teacher ??= $this->teacher;
        $record = $this->makeRecord($teacher);

        return $this->svc->submit($record, $q, $teacher, null);
    }

    private function tabs(User $user): array
    {
        $tabs = [];
        $this->actingAs($user)->get(route('approvals.inbox'))->assertOk()
            ->assertInertia(function ($page) use (&$tabs) {
                $tabs = $page->toArray()['props']['tabs'];
            });

        return collect($tabs)->keyBy('type')->all();
    }

    private function ids(array $tabs, string $type): array
    {
        return collect($tabs[$type]['items'] ?? [])->pluck('id')->all();
    }

    public function test_each_approver_sees_only_the_items_waiting_at_their_stage(): void
    {
        $a = $this->submitted();
        $otherTeacher = User::factory()->create();
        $otherAuh = $this->unitHeadFor($otherTeacher);
        $b = $this->submitted($otherTeacher);

        $this->assertSame([$a->id], $this->ids($this->tabs($this->auh), 'class_record_quarters'));
        $this->assertSame([$b->id], $this->ids($this->tabs($otherAuh), 'class_record_quarters'));
        $this->assertArrayNotHasKey('class_record_quarters', $this->tabs($this->cid));    // nothing at the CID stage yet

        $this->svc->approve($a, $this->auh, null);
        $this->assertSame([$a->id], $this->ids($this->tabs($this->acidaa), 'class_record_quarters'));
        $this->assertArrayNotHasKey('class_record_quarters', $this->tabs($this->auh));      // AUH's own is done

        $this->svc->approve($a->fresh(), $this->acidaa, null);
        $this->assertSame([$a->id], $this->ids($this->tabs($this->cid), 'class_record_quarters'));
    }

    public function test_administrator_sees_every_open_item_and_a_teacher_has_no_inbox(): void
    {
        $a = $this->submitted();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->assertSame([$a->id], $this->ids($this->tabs($admin->fresh()), 'class_record_quarters'));
        $this->actingAs($this->teacher)->get(route('approvals.inbox'))->assertForbidden();
    }

    public function test_unlock_requests_have_their_own_tab(): void
    {
        $a = $this->submitted();
        $this->svc->approve($a, $this->auh, null);
        $this->svc->approve($a->fresh(), $this->acidaa, null);
        $this->svc->approve($a->fresh(), $this->cid, null);
        $u = $this->svc->requestUnlock($a->classRecord, 1, $this->teacher, 'Wrong score entered', null);

        $tabs = $this->tabs($this->auh);

        $this->assertSame([$u->id], $this->ids($tabs, 'class_record_unlock_requests'));
        $this->assertArrayNotHasKey('class_record_quarters', $tabs);
    }

    public function test_list_items_are_light_and_point_at_the_record(): void
    {
        $this->submitted();

        $item = $this->tabs($this->auh)['class_record_quarters']['items'][0];

        $this->assertStringContainsString('Q1', $item['summary']);
        $this->assertNotEmpty($item['view_url']);
        $this->assertFalse($item['overdue']);
        $this->assertArrayNotHasKey('stats', $item);              // loaded on demand, see approvals.class-record-detail
        $this->assertArrayNotHasKey('timeline', $item);
        $this->assertNotEmpty($item['detail_url']);
    }

    public function test_approving_through_the_inbox_signs_and_advances(): void
    {
        $a = $this->submitted();

        $this->actingAs($this->cid)->post(route('approvals.approve', ['type' => 'class_record_quarters', 'id' => $a->id]))->assertForbidden();
        $this->actingAs($this->auh)->post(route('approvals.approve', ['type' => 'class_record_quarters', 'id' => $a->id]))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $a->fresh()->status);
        $this->assertSame($this->auh->id, (int) $a->fresh()->auh_by_id);
    }

    public function test_an_item_already_acted_on_returns_409(): void
    {
        $a = $this->submitted();
        $this->svc->approve($a, $this->auh, null);
        $this->svc->approve($a->fresh(), $this->acidaa, null);
        $this->svc->approve($a->fresh(), $this->cid, null);

        $this->actingAs($this->cid)->post(route('approvals.approve', ['type' => 'class_record_quarters', 'id' => $a->id]))->assertStatus(409);
    }

    public function test_wrong_pin_through_the_inbox_is_a_pin_error_and_changes_nothing(): void
    {
        $a = $this->submitted();
        $this->auh->forceFill(['signature_pin' => '123456'])->save();

        $this->actingAs($this->auh->fresh())->post(route('approvals.approve', ['type' => 'class_record_quarters', 'id' => $a->id]), ['pin' => '000000'])
            ->assertSessionHasErrors('pin');

        $this->assertSame(Approval::STATUS_AWAITING_AUH, $a->fresh()->status);
    }

    public function test_declining_needs_a_reason_and_returns_the_quarter_to_the_teacher(): void
    {
        $a = $this->submitted();
        $url = route('approvals.decline', ['type' => 'class_record_quarters', 'id' => $a->id]);

        $this->actingAs($this->auh)->postJson($url, [])->assertStatus(422);
        $this->actingAs($this->auh)->post($url, ['reason' => 'Scores missing'])->assertRedirect();

        $this->assertSame(Approval::STATUS_RETURNED, $a->fresh()->status);
        $this->assertSame('Scores missing', $a->fresh()->reason);
    }

    public function test_the_pending_badge_counts_class_record_items(): void
    {
        $this->submitted();

        $this->assertSame(1, (new ApprovalInboxService($this->auh))->totalPendingCount());
        $this->assertSame(0, (new ApprovalInboxService($this->cid))->totalPendingCount());
    }

    public function test_an_approver_can_open_the_record_read_only_and_a_stranger_cannot(): void
    {
        $a = $this->submitted();
        $stranger = User::factory()->create();

        $this->actingAs($this->auh)->get(route('class-records.page.show', $a->class_record_id))->assertOk();
        $this->actingAs($this->acidaa)->get(route('class-records.page.show', $a->class_record_id))->assertOk();
        $this->actingAs($stranger)->get(route('class-records.page.show', $a->class_record_id))->assertForbidden();
    }

    public function test_an_unassigned_stage_is_visible_to_the_administrator_so_it_is_never_stranded(): void
    {
        $noHeadTeacher = User::factory()->create();          // no unit head at all
        $a = $this->submitted($noHeadTeacher);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->assertNull($a->auh_user_id);
        $this->assertContains($a->id, $this->ids($this->tabs($admin->fresh()), 'class_record_quarters'));
    }
}
