<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Accomplishment;
use App\Models\AccomplishmentPhoto;
use App\Models\Committee;
use App\Models\CommitteeTask;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Division;
use App\Models\User;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** My Accomplishments <-> IPCR V2: ownership, period, locking, proofs, pull-into-IPCR and the committee board copy. */
class AccomplishmentIpcrTest extends TestCase
{
    use RefreshDatabase;

    private IPCRRatingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->period = IPCRRatingPeriod::create([
            'label' => 'FY2026-2', 'year' => 2026, 'semester' => 2, 'status' => 'open', 'is_current' => true,
            'start_date' => '2026-07-01', 'end_date' => '2026-12-31',
        ]);
    }

    private function employee(): User
    {
        return User::factory()->create(['email_verified_at' => now(), 'account_type' => 'employee']);
    }

    private function record(User $u, string $status = IpcrV2WorkflowService::STATUS_TARGETS_APPROVED): array
    {
        $r = IpcrV2Record::create(['user_id' => $u->id, 'rating_period_id' => $this->period->id, 'status' => $status]);
        $core = $r->coreItems()->create(['label' => 'Teaching', 'weight_percent' => 100]);
        $support = $r->supportItems()->create(['label' => 'Committee work']);

        return [$r, $core, $support];
    }

    private function entry(User $u, array $o = []): Accomplishment
    {
        return Accomplishment::create($o + ['user_id' => $u->id, 'accomplishment_date' => '2026-09-10', 'description' => 'Did a thing.']);
    }

    // ── ownership / period ───────────────────────────────────────────────────

    public function test_an_entry_cannot_be_linked_to_someone_elses_ipcr_item(): void
    {
        $me = $this->employee(); $other = $this->employee();
        [, , $theirSupport] = $this->record($other);

        $this->actingAs($me)->post(route('my-accomplishments.store'), [
            'accomplishment_date' => '2026-09-10', 'description' => 'x', 'ipcr_v2_support_item_id' => $theirSupport->id,
        ])->assertSessionHasErrors('ipcr_v2_support_item_id');

        $this->assertSame(0, Accomplishment::count());
    }

    public function test_an_entry_links_to_my_own_item_and_only_one_link_is_allowed(): void
    {
        $me = $this->employee();
        [, $core, $support] = $this->record($me);

        $this->actingAs($me)->post(route('my-accomplishments.store'), [
            'accomplishment_date' => '2026-09-10', 'description' => 'ok', 'ipcr_v2_support_item_id' => $support->id,
        ])->assertRedirect();
        $this->assertSame($support->id, Accomplishment::first()->ipcr_v2_support_item_id);

        $this->actingAs($me)->post(route('my-accomplishments.store'), [
            'accomplishment_date' => '2026-09-10', 'description' => 'two', 'ipcr_v2_support_item_id' => $support->id, 'ipcr_v2_core_item_id' => $core->id,
        ])->assertSessionHasErrors('ipcr_plan_id');
    }

    public function test_the_date_must_fall_inside_the_linked_ipcr_period(): void
    {
        $me = $this->employee();
        [, , $support] = $this->record($me);

        $this->actingAs($me)->post(route('my-accomplishments.store'), [
            'accomplishment_date' => '2025-01-15', 'description' => 'too early', 'ipcr_v2_support_item_id' => $support->id,
        ])->assertSessionHasErrors('accomplishment_date');
    }

    public function test_a_finalized_ipcr_freezes_its_linked_entries(): void
    {
        $me = $this->employee();
        [$record, , $support] = $this->record($me);
        $a = $this->entry($me, ['ipcr_v2_support_item_id' => $support->id]);
        $record->update(['status' => IpcrV2WorkflowService::STATUS_DIRECTOR_SIGNED]);

        $this->actingAs($me)->delete(route('my-accomplishments.destroy', $a->id))->assertForbidden();
        $this->actingAs($me)->put(route('my-accomplishments.update', $a->id), ['accomplishment_date' => '2026-09-10', 'description' => 'edit'])->assertForbidden();
    }

    public function test_an_invalid_month_filter_does_not_error(): void
    {
        $me = $this->employee();
        $this->actingAs($me)->get(route('my-accomplishments.index', ['month' => 'abc']))->assertOk();
        $this->actingAs($me)->getJson(route('my-accomplishments.monthly-report', ['month' => 'zzz']))->assertOk();
    }

    // ── proofs ───────────────────────────────────────────────────────────────

    private function upload(User $u, Accomplishment $a, string $mime, string $bytes = 'fake-bytes')
    {
        return $this->actingAs($u)->postJson(route('my-accomplishments.upload-photo', $a->id), [
            'photo_base64' => "data:{$mime};base64," . base64_encode($bytes),
        ]);
    }

    public function test_proofs_are_stored_on_private_s3_and_opened_only_by_authorized_people(): void
    {
        Storage::fake('s3');
        $me = $this->employee(); $stranger = $this->employee();
        $a = $this->entry($me);

        $this->upload($me, $a, 'image/png', 'png-bytes')->assertStatus(302);
        $photo = AccomplishmentPhoto::firstOrFail();
        Storage::disk('s3')->assertExists($photo->local_path);
        $this->assertStringStartsWith('accomplishments/' . $me->id . '/', $photo->local_path);
        $this->assertStringContainsString('/photos/' . $photo->id . '/file', $photo->url);

        $this->actingAs($me)->get(route('my-accomplishments.photos.file', $photo->id))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($stranger)->get(route('my-accomplishments.photos.file', $photo->id))->assertForbidden();

        $perm = Permission::firstOrCreate(['name' => 'ipcr.v2.monitor'], ['module' => 'IPCR', 'description' => 'x']);
        $role = Role::create(['name' => 'Reviewer']);
        $role->permissions()->attach($perm->id);
        $hr = $this->employee();
        $hr->roles()->attach($role->id);
        $this->actingAs($hr)->get(route('my-accomplishments.photos.file', $photo->id))->assertOk();
    }

    public function test_an_approver_outside_the_owners_chain_cannot_open_the_proof_but_the_chain_can(): void
    {
        Storage::fake('s3');
        $me = $this->employee();
        $a = $this->entry($me);
        $this->upload($me, $a, 'image/png', 'png-bytes')->assertStatus(302);
        $photo = AccomplishmentPhoto::firstOrFail();
        $url = route('my-accomplishments.photos.file', $photo->id);

        $perm = Permission::firstOrCreate(['name' => 'ipcr.v2.approve'], ['module' => 'IPCR', 'description' => 'x']);
        $role = Role::create(['name' => 'Approver']);
        $role->permissions()->attach($perm->id);
        $approver = $this->employee();
        $approver->roles()->attach($role->id);
        $this->actingAs($approver)->get($url)->assertForbidden();

        $chief = $this->employee();
        $division = Division::create(['division_name' => 'Chain Division', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $me->forceFill(['division_id' => $division->id])->save();
        $this->actingAs($chief)->get($url)->assertOk();
        $this->actingAs($approver)->get($url)->assertForbidden();
    }

    public function test_pdf_proofs_are_accepted_and_oversize_or_bad_types_are_rejected(): void
    {
        Storage::fake('s3');
        $me = $this->employee();
        $a = $this->entry($me);

        $this->upload($me, $a, 'application/pdf', '%PDF-1.4')->assertStatus(302);
        $this->assertSame(1, AccomplishmentPhoto::count());

        $this->upload($me, $a, 'application/zip', 'zip')->assertSessionHasErrors('photo');
        $this->upload($me, $a, 'image/png', str_repeat('a', 5 * 1024 * 1024 + 10))->assertSessionHasErrors('photo');
        $this->assertSame(1, AccomplishmentPhoto::count());

        $this->actingAs($me)->postJson(route('my-accomplishments.upload-photo', $a->id), ['drive_link' => 'https://evil.example.com/x'])
            ->assertStatus(422)->assertJsonValidationErrors('drive_link');
    }

    public function test_deleting_a_proof_or_entry_removes_the_s3_file(): void
    {
        Storage::fake('s3');
        $me = $this->employee();
        $a = $this->entry($me);
        $this->upload($me, $a, 'image/png');
        $path = AccomplishmentPhoto::first()->local_path;

        $this->actingAs($me)->delete(route('my-accomplishments.delete-photo', AccomplishmentPhoto::first()->id))->assertRedirect();
        Storage::disk('s3')->assertMissing($path);

        $this->upload($me, $a, 'image/png');
        $path2 = AccomplishmentPhoto::first()->local_path;
        $this->actingAs($me)->delete(route('my-accomplishments.destroy', $a->id))->assertRedirect();
        Storage::disk('s3')->assertMissing($path2);
    }

    // ── pull into IPCR (employee-triggered) ──────────────────────────────────

    public function test_pull_appends_entries_to_the_item_sets_the_mov_and_is_idempotent(): void
    {
        $me = $this->employee();
        [, , $support] = $this->record($me);
        $a1 = $this->entry($me, ['description' => 'First thing', 'accomplishment_date' => '2026-08-01']);
        $a2 = $this->entry($me, ['description' => 'Second thing', 'accomplishment_date' => '2026-09-01']);
        AccomplishmentPhoto::create(['accomplishment_id' => $a1->id, 'google_drive_link' => 'https://drive.google.com/file/d/1', 'file_name' => 'Drive Link']);

        $payload = ['item_type' => 'support', 'item_id' => $support->id, 'accomplishment_ids' => [$a1->id, $a2->id]];
        $this->actingAs($me)->post(route('my-accomplishments.pull-into-ipcr'), $payload)->assertRedirect();

        $support->refresh();
        $this->assertStringContainsString('First thing', $support->actual_accomplishment);
        $this->assertStringContainsString('Second thing', $support->actual_accomplishment);
        $this->assertSame('https://drive.google.com/file/d/1', $support->mov_link);
        $this->assertNotNull($a1->fresh()->pulled_at);
        $this->assertSame($support->id, $a2->fresh()->ipcr_v2_support_item_id);

        $before = $support->actual_accomplishment;
        $this->actingAs($me)->post(route('my-accomplishments.pull-into-ipcr'), $payload)->assertSessionHas('warning');
        $this->assertSame($before, $support->fresh()->actual_accomplishment);
    }

    public function test_pull_is_blocked_before_targets_are_approved_for_other_peoples_items_and_when_too_long(): void
    {
        $me = $this->employee(); $other = $this->employee();
        [, , $mine] = $this->record($me, IpcrV2WorkflowService::STATUS_FOR_REVIEW);
        [, , $theirs] = $this->record($other);
        $a = $this->entry($me);

        $this->actingAs($me)->post(route('my-accomplishments.pull-into-ipcr'), ['item_type' => 'support', 'item_id' => $mine->id, 'accomplishment_ids' => [$a->id]])
            ->assertSessionHasErrors('item_id');
        $this->actingAs($me)->post(route('my-accomplishments.pull-into-ipcr'), ['item_type' => 'support', 'item_id' => $theirs->id, 'accomplishment_ids' => [$a->id]])
            ->assertForbidden();

        $mine->ipcr->update(['status' => IpcrV2WorkflowService::STATUS_TARGETS_APPROVED]);
        $big = $this->entry($me, ['description' => str_repeat('word ', 380)]);
        $this->actingAs($me)->post(route('my-accomplishments.pull-into-ipcr'), ['item_type' => 'support', 'item_id' => $mine->id, 'accomplishment_ids' => [$big->id]])
            ->assertSessionHasErrors('accomplishment_ids');
        $this->assertNull($mine->fresh()->actual_accomplishment);
    }

    // ── committee board -> diary ─────────────────────────────────────────────

    private function boardUpdate(User $u, bool $accomplishment = true)
    {
        $committee = Committee::create(['name' => 'Awards Committee']);
        $task = CommitteeTask::create(['committee_id' => $committee->id, 'title' => 'Plan ceremony', 'status' => 'working_on_it', 'priority' => 'medium', 'created_by' => $u->id]);
        $task->assignees()->sync([$u->id]);

        return [$committee, $task, $task->updates()->create(['user_id' => $u->id, 'body' => 'Booked the venue.', 'is_accomplishment' => $accomplishment, 'mov_link' => $accomplishment ? 'https://drive.google.com/x' : null])];
    }

    public function test_posting_a_board_accomplishment_adds_a_diary_entry_once_and_never_touches_the_ipcr(): void
    {
        $me = $this->employee();
        [$record, , $support] = $this->record($me);
        [$committee, $task] = $this->boardUpdate($me, false);

        $this->actingAs($me)->post(route('committee-tasks.updates.store', $task->id), ['body' => 'Done: booked venue', 'is_accomplishment' => true, 'mov_link' => 'https://drive.google.com/y'])->assertRedirect();

        $entry = Accomplishment::firstOrFail();
        $this->assertStringContainsString('Awards Committee', $entry->description);
        $this->assertNotNull($entry->committee_task_update_id);
        $this->assertSame(1, $entry->photos()->count());
        $this->assertNull($support->fresh()->actual_accomplishment);   // nothing pushed into the IPCR

        // re-import is idempotent
        $this->actingAs($me)->post(route('my-accomplishments.committee-updates.import', $entry->committee_task_update_id))->assertRedirect();
        $this->assertSame(1, Accomplishment::count());
    }

    public function test_only_the_author_can_import_a_board_post_and_importable_posts_are_listed(): void
    {
        $me = $this->employee(); $other = $this->employee();
        [, , $update] = $this->boardUpdate($me);

        $this->actingAs($other)->post(route('my-accomplishments.committee-updates.import', $update->id))->assertForbidden();
        $this->actingAs($me)->get(route('my-accomplishments.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->has('committeeUpdates', 1));

        $this->actingAs($me)->post(route('my-accomplishments.committee-updates.import-all'))->assertRedirect();
        $this->actingAs($me)->get(route('my-accomplishments.index'))->assertInertia(fn ($p) => $p->has('committeeUpdates', 0));
    }

    // ── reviewers see the evidence ───────────────────────────────────────────

    public function test_the_ipcr_v2_show_page_carries_the_linked_evidence(): void
    {
        $me = $this->employee();
        [$record, , $support] = $this->record($me);
        $a = $this->entry($me, ['ipcr_v2_support_item_id' => $support->id, 'pulled_at' => now()]);
        AccomplishmentPhoto::create(['accomplishment_id' => $a->id, 'google_drive_link' => 'https://drive.google.com/z', 'file_name' => 'Drive Link']);

        $perm = Permission::firstOrCreate(['name' => 'ipcr.v2.view'], ['module' => 'IPCR', 'description' => 'x']);
        $role = Role::create(['name' => 'Emp']);
        $role->permissions()->attach($perm->id);
        $me->roles()->attach($role->id);

        $this->actingAs($me)->get(route('employee-ipcr-v2.show', $record->id))->assertOk()
            ->assertInertia(fn ($p) => $p->where("evidence.support.{$support->id}.0.pulled", true)
                ->where("evidence.support.{$support->id}.0.proofs.0.url", 'https://drive.google.com/z'));
    }
}
