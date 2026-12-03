<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use App\Jobs\NotifyAlpNoticeJob;
use Tests\TestCase;

class AlpNoticeControllerTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        Storage::fake('s3');
    }

    private function user(array $permissions = ['alp.view']): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Role '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id]);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    private function cycle(?User $coordinator = null): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => 'Club '.uniqid(), 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited', 'coordinator_id' => $coordinator?->id]);
    }

    private function payload(AlpProgramCycle $cycle, array $overrides = []): array
    {
        return array_merge([
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '<p>No classes.</p>',
            'memo_no' => 'OCD-2026-112', 'issued_by' => 'Campus Director', 'date_issued' => '2026-11-10',
            'effective_from' => '2026-11-12', 'effective_to' => '2026-11-12', 'audience' => 'selected', 'cycle_ids' => [$cycle->id],
        ], $overrides);
    }

    private function pdf(): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    public function test_a_coordinator_posts_a_notice_with_a_memo_attached(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);

        $res = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'Memo.pdf', 'data' => $this->pdf()]]]);

        $res->assertCreated()->assertJsonPath('notice.title', 'Suspension of classes')->assertJsonPath('notice.files.0.name', 'Memo.pdf');
        $this->assertSame(1, AlpNotice::count());
    }

    public function test_validation_rules_for_each_category(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $post = fn (array $o) => $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle, $o));

        $post(['category' => 'party'])->assertStatus(422)->assertJsonValidationErrors('category');
        $post(['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
        $post(['effective_from' => null, 'effective_to' => null])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        $post(['effective_from' => '2026-11-12', 'effective_to' => '2026-11-10'])->assertStatus(422)->assertJsonValidationErrors('effective_to');
        $post(['memo_no' => null])->assertStatus(422)->assertJsonValidationErrors('memo_no');
        $post(['date_issued' => now()->addDays(3)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('date_issued');
        $post(['audience' => 'selected', 'cycle_ids' => []])->assertStatus(422)->assertJsonValidationErrors('cycle_ids');
        $post(['category' => 'advisory', 'memo_no' => null, 'effective_from' => null, 'effective_to' => null])->assertCreated();
        $this->assertSame(1, AlpNotice::count());
    }

    public function test_another_clubs_coordinator_is_refused(): void
    {
        $other = $this->user();
        $cycle = $this->cycle($this->user());

        $this->actingAs($other)->postJson(route('alp.notices.store'), $this->payload($cycle))->assertForbidden();
        $this->assertSame(0, AlpNotice::count());
    }

    public function test_a_coordinator_can_edit_but_an_archived_notice_cannot_be_edited(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $id = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle))->json('notice.id');

        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['title' => 'Suspension of ALP classes (corrected)'])->assertOk()
            ->assertJsonPath('notice.title', 'Suspension of ALP classes (corrected)');

        $this->actingAs($coordinator)->postJson(route('alp.notices.archive', $id), ['reason' => 'Superseded'])->assertOk()->assertJsonPath('notice.status', 'archived');
        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['title' => 'Again'])->assertStatus(422);
    }

    public function test_archive_needs_a_reason(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $id = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle))->json('notice.id');

        $this->actingAs($coordinator)->postJson(route('alp.notices.archive', $id), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame(1, AlpNotice::count());
    }

    public function test_an_attachment_can_be_removed_and_replaced_while_the_record_is_kept(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $res = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'Wrong.pdf', 'data' => $this->pdf()]]]);
        $id = $res->json('notice.id');
        $old = $res->json('notice.files.0');

        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['remove_file_ids' => [$old['id']], 'files' => [['name' => 'Right.pdf', 'data' => $this->pdf()]]])
            ->assertOk()->assertJsonCount(1, 'notice.files')->assertJsonPath('notice.files.0.name', 'Right.pdf');

        $this->actingAs($coordinator)->get($old['url'])->assertNotFound();
        $this->assertDatabaseHas('alp_notice_files', ['id' => $old['id'], 'removed_by' => $coordinator->id]);
    }

    public function test_a_file_of_another_notice_cannot_be_removed_through_this_one(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $a = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'A.pdf', 'data' => $this->pdf()]]]);
        $b = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle, ['title' => 'Notice B']));

        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $b->json('notice.id')), ['remove_file_ids' => [$a->json('notice.files.0.id')]])->assertOk();

        $this->actingAs($coordinator)->get($a->json('notice.files.0.url'))->assertOk();
    }

    public function test_a_notice_never_holds_more_than_five_live_attachments(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $files = fn (int $n) => array_map(fn ($i) => ['name' => "F{$i}.pdf", 'data' => $this->pdf()], range(1, $n));
        $res = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => $files(5)]);
        $id = $res->json('notice.id');

        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['files' => $files(1)])->assertStatus(422)->assertJsonValidationErrors('files');
        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['remove_file_ids' => [$res->json('notice.files.0.id')], 'files' => $files(1)])
            ->assertOk()->assertJsonCount(5, 'notice.files');
    }

    public function test_deleting_a_notice_hides_it_everywhere_but_keeps_the_record(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $res = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'Memo.pdf', 'data' => $this->pdf()]]]);
        $id = $res->json('notice.id');

        $this->actingAs($coordinator)->deleteJson(route('alp.notices.destroy', $id), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->user())->deleteJson(route('alp.notices.destroy', $id), ['reason' => 'Not mine'])->assertForbidden();
        $this->actingAs($coordinator)->deleteJson(route('alp.notices.destroy', $id), ['reason' => 'Posted by mistake'])->assertOk();

        $this->assertDatabaseHas('alp_notices', ['id' => $id, 'status' => 'deleted', 'deleted_by' => $coordinator->id, 'delete_reason' => 'Posted by mistake']);
        $this->actingAs($coordinator)->getJson(route('alp.cycles.notices.index', $cycle))->assertJsonCount(0, 'notices');
        $this->assertCount(0, app(\App\Services\ALP\AlpNoticeService::class)->register($coordinator, []));
        $this->assertCount(0, app(\App\Services\ALP\AlpNoticeService::class)->suspensionsFor($cycle));
        $this->actingAs($coordinator)->get($res->json('notice.files.0.url'))->assertNotFound();
        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['title' => 'Again'])->assertNotFound();
        $this->actingAs($coordinator)->postJson(route('alp.notices.archive', $id), ['reason' => 'Again'])->assertNotFound();
    }

    public function test_an_archived_notice_can_still_be_deleted(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $id = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle))->json('notice.id');
        $this->actingAs($coordinator)->postJson(route('alp.notices.archive', $id), ['reason' => 'Superseded'])->assertOk();

        $this->actingAs($coordinator)->deleteJson(route('alp.notices.destroy', $id), ['reason' => 'Duplicate'])->assertOk();
    }

    public function test_the_cycle_notice_list_is_visible_to_people_who_can_view_the_cycle(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle))->assertCreated();

        $this->actingAs($coordinator)->getJson(route('alp.cycles.notices.index', $cycle))->assertOk()->assertJsonCount(1, 'notices');
        $this->actingAs($this->user())->getJson(route('alp.cycles.notices.index', $cycle))->assertForbidden();
        $this->actingAs($this->user(['alp.audit']))->getJson(route('alp.cycles.notices.index', $cycle))->assertOk();
    }

    public function test_attachments_are_served_privately_to_staff_who_can_view_the_cycle(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $res = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'Memo.pdf', 'data' => $this->pdf()]]]);
        $url = $res->json('notice.files.0.url');

        $this->actingAs($coordinator)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->user())->get($url)->assertForbidden();
        $this->actingAs($this->user(['alp.view']))->get($url)->assertForbidden();
    }

    public function test_a_file_of_another_notice_cannot_be_fetched_through_this_one(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);
        $a = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'A.pdf', 'data' => $this->pdf()]]]);
        $b = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle, ['title' => 'Notice B']));

        $fileId = $a->json('notice.files.0.id');
        $this->actingAs($coordinator)->get(route('alp.notices.files.show', [$b->json('notice.id'), $fileId]))->assertNotFound();
    }

    public function test_a_bad_attachment_returns_a_readable_422(): void
    {
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);

        $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle) + ['files' => [['name' => 'x.exe', 'data' => 'data:application/x-msdownload;base64,'.base64_encode('MZ')]]])
            ->assertStatus(422);
        $this->assertSame(0, AlpNotice::count());
    }

    public function test_publishing_queues_the_member_notification_once(): void
    {
        Bus::fake();
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);

        $id = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle))->json('notice.id');

        Bus::assertDispatchedTimes(NotifyAlpNoticeJob::class, 1);
        Bus::assertDispatched(NotifyAlpNoticeJob::class, fn ($job) => $job->noticeId === $id);
    }

    public function test_a_record_only_notice_and_an_edit_queue_no_notification(): void
    {
        Bus::fake();
        $coordinator = $this->user();
        $cycle = $this->cycle($coordinator);

        $id = $this->actingAs($coordinator)->postJson(route('alp.notices.store'), $this->payload($cycle, ['record_only' => true]))->json('notice.id');
        $this->actingAs($coordinator)->putJson(route('alp.notices.update', $id), ['title' => 'Corrected title'])->assertOk();

        Bus::assertNotDispatched(NotifyAlpNoticeJob::class);
    }
}
