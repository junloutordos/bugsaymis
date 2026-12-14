<?php

namespace Tests\Feature\ResidenceHall;

use App\Mail\RhHousekeepingBatchMail;
use App\Models\Permission;
use App\Models\ResidenceHall\RhClinicReferrer;
use App\Models\ResidenceHall\RhHousekeepingBatch;
use App\Models\ResidenceHall\RhHousekeepingCheck;
use App\Models\ResidenceHall\RhRoom;
use App\Models\Role;
use App\Models\User;
use App\Services\ResidenceHall\HousekeepingChecklistService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** SWR-2026-0057 — online Good Housekeeping Checklist (PSHS-00-F-RHU-05). */
class HousekeepingChecklistTest extends TestCase
{
    use \Tests\Feature\Delegation\Concerns\DelegationFixtures;
    use RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private string $date;
    private User $assistant;
    private User $chief;
    private RhRoom $r1;
    private RhRoom $r2;
    private RhClinicReferrer $inspector;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->date      = now()->previous('Monday')->toDateString();
        $this->assistant = $this->user('Dorm Assistant', ['rh.housekeeping.submit', 'rh.housekeeping.view']);
        $this->chief     = $this->user('SSD Chief Test', ['rh.housekeeping.review', 'rh.housekeeping.export', 'rh.housekeeping.view']);
        $this->r1        = RhRoom::create(['residence_hall' => 'BRH', 'room_number' => '1']);
        $this->r2        = RhRoom::create(['residence_hall' => 'BRH', 'room_number' => '2']);
        $this->inspector = RhClinicReferrer::create(['name' => 'Mr. In-Charge', 'role_label' => 'Dorm Manager', 'residence_hall' => 'BRH', 'is_active' => true]);
    }

    private function user(string $role, array $perms, ?string $hall = null): User
    {
        $r = Role::create(['name' => $role . ' ' . uniqid()]);
        foreach ($perms as $p) {
            $r->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'ResidenceHall', 'description' => $p]));
        }
        $u = User::factory()->create(['account_type' => 'employee', 'status' => 'active', 'rh_hall' => $hall, 'email' => uniqid() . '@crc.pshs.edu.ph']);
        $u->roles()->attach($r->id);
        $u->forceFill(['signature_pin' => Hash::make('123456')])->save();

        return $u;
    }

    private function scores(int $v = 3): array
    {
        return array_fill_keys(range(1, 12), $v);
    }

    private function save(User $u, RhRoom $room, array $scores, ?string $date = null)
    {
        return $this->actingAs($u)->post(route('rh.housekeeping.store'), [
            'hall' => $room->residence_hall, 'date' => $date ?? $this->date, 'room_id' => $room->id, 'scores' => $scores,
        ]);
    }

    private function submit(User $u, string $pin = '123456', ?int $inspector = null)
    {
        return $this->actingAs($u)->post(route('rh.housekeeping.submit'), [
            'hall' => 'BRH', 'date' => $this->date, 'inspector_id' => $inspector ?? $this->inspector->id, 'pin' => $pin,
        ]);
    }

    private function scoreAll(int $v = 3): void
    {
        $this->save($this->assistant, $this->r1, $this->scores($v));
        $this->save($this->assistant, $this->r2, $this->scores($v));
    }

    private function submittedBatch(): RhHousekeepingBatch
    {
        $this->scoreAll();
        $this->submit($this->assistant)->assertSessionHasNoErrors();

        return RhHousekeepingBatch::where('residence_hall', 'BRH')->where('batch_date', $this->date)->firstOrFail();
    }

    // ── Scoring ──────────────────────────────────────────────────────────────

    public function test_the_items_are_the_twelve_on_the_paper_form(): void
    {
        $this->assertCount(12, HousekeepingChecklistService::ITEMS);
        $this->assertSame('Towels are hung properly', HousekeepingChecklistService::ITEMS[8]);
        $this->assertSame('Toilet and sink are clean and free from stain and bad odor.', HousekeepingChecklistService::ITEMS[12]);
    }

    public function test_server_computes_total_average_and_result(): void
    {
        $this->save($this->assistant, $this->r1, $this->scores(3))->assertSessionHasNoErrors();
        $c = RhHousekeepingCheck::where('rh_room_id', $this->r1->id)->first();
        $this->assertEquals(36, (float) $c->total_score);
        $this->assertEquals(3.00, (float) $c->average_score);
        $this->assertTrue($c->passed);

        $mixed = $this->scores(3);
        $mixed[1] = 1; $mixed[2] = 2; $mixed[3] = 2;   // 36 - 2 - 1 - 1 = 32 → 2.67
        $this->save($this->assistant, $this->r1, $mixed);
        $c->refresh();
        $this->assertEquals(32, (float) $c->total_score);
        $this->assertEquals(2.67, (float) $c->average_score);
        $this->assertFalse($c->passed);
        $this->assertSame(1, RhHousekeepingCheck::count(), 'Saving a room again updates it.');
    }

    public function test_every_item_must_be_scored_from_1_to_4(): void
    {
        $partial = $this->scores(); unset($partial[5]);
        $this->save($this->assistant, $this->r1, $partial)->assertSessionHasErrors('scores');

        $bad = $this->scores(); $bad[2] = 5;
        $this->save($this->assistant, $this->r1, $bad)->assertSessionHasErrors('scores');

        $this->assertSame(0, RhHousekeepingCheck::count());
    }

    public function test_weekend_and_future_dates_are_refused(): void
    {
        $this->save($this->assistant, $this->r1, $this->scores(), now()->previous('Saturday')->toDateString())->assertSessionHasErrors('date');
        $this->save($this->assistant, $this->r1, $this->scores(), now()->addDays(3)->toDateString())->assertSessionHasErrors('date');
    }

    // ── Access ───────────────────────────────────────────────────────────────

    public function test_view_only_user_cannot_score_and_other_hall_is_hidden(): void
    {
        $viewer = $this->user('Viewer', ['rh.housekeeping.view']);
        $this->save($viewer, $this->r1, $this->scores())->assertForbidden();

        $girls = $this->user('Girls staff', ['rh.housekeeping.submit'], 'GRH');
        $this->save($girls, $this->r1, $this->scores())->assertNotFound();
        $this->actingAs($girls)->get(route('rh.housekeeping.index', ['hall' => 'BRH']))->assertNotFound();
    }

    public function test_index_lists_the_halls_rooms(): void
    {
        $this->save($this->assistant, $this->r1, $this->scores());

        $this->actingAs($this->assistant)->get(route('rh.housekeeping.index', ['hall' => 'BRH', 'date' => $this->date]))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('ResidenceHall/Housekeeping/Index')
                ->has('rooms', 2)
                ->where('rooms.0.check.total', 36)
                ->where('rooms.1.check', null)
                ->where('batch.status', 'draft')
                ->where('inspectors', fn ($i) => collect($i)->contains('name', 'Mr. In-Charge'))
                ->where('can.submit', true)->where('can.review', false));
    }

    // ── Submit ───────────────────────────────────────────────────────────────

    public function test_cannot_submit_until_every_room_is_scored(): void
    {
        $this->save($this->assistant, $this->r1, $this->scores());

        $this->submit($this->assistant)->assertSessionHasErrors('status');
        $this->assertSame('draft', RhHousekeepingBatch::first()->status);
    }

    public function test_submit_needs_a_listed_inspector_and_the_right_pin(): void
    {
        $this->scoreAll();
        $stranger = RhClinicReferrer::create(['name' => 'Nurse', 'role_label' => 'Dorm Staff', 'residence_hall' => 'BRH', 'is_active' => true]);

        $this->submit($this->assistant, '123456', $stranger->id)->assertSessionHasErrors('inspector');
        $this->submit($this->assistant, '000000')->assertSessionHasErrors('pin');
        $this->assertSame('draft', RhHousekeepingBatch::first()->status);
    }

    public function test_submit_locks_the_day_and_notifies_the_chief(): void
    {
        $batch = $this->submittedBatch();

        $this->assertSame('submitted', $batch->status);
        $this->assertSame('Mr. In-Charge', $batch->inspected_by_name);
        $this->assertSame($this->assistant->id, $batch->submitted_by);
        $this->assertTrue($batch->submit_pin_verified);
        $this->assertSame($this->assistant->id, $this->assistant->id);
        $this->assertTrue($this->chief->notifications()->exists(), 'The SSD Chief gets an in-app notice.');
        Mail::assertQueued(RhHousekeepingBatchMail::class, fn ($m) => $m->recipient->is($this->chief));

        $this->save($this->assistant, $this->r1, $this->scores(4))->assertSessionHasErrors('status');
        $this->submit($this->assistant)->assertSessionHasErrors('status');
    }

    public function test_batch_is_late_only_outside_the_morning_window(): void
    {
        $tz = config('app.timezone');

        Carbon::setTestNow(Carbon::parse("{$this->date} 07:15", $tz));
        $this->assertFalse($this->submittedBatch()->is_late);
        RhHousekeepingBatch::query()->delete(); RhHousekeepingCheck::query()->delete();

        Carbon::setTestNow(Carbon::parse("{$this->date} 10:30", $tz));
        $this->assertTrue($this->submittedBatch()->is_late);
        Carbon::setTestNow();
    }

    // ── Review ───────────────────────────────────────────────────────────────

    public function test_chief_conforms_the_whole_batch_with_pin(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '000000'])->assertSessionHasErrors('pin');
        $this->assertSame('submitted', $batch->fresh()->status);

        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456', 'remarks' => 'Good'])->assertSessionHasNoErrors();
        $batch->refresh();
        $this->assertSame('conformed', $batch->status);
        $this->assertSame($this->chief->id, $batch->reviewed_by);
        $this->assertNotNull($batch->reviewed_at);
        $this->assertSame('Good', $batch->review_remarks);
        $this->assertTrue($this->assistant->notifications()->exists(), 'The Dorm Assistant is told it was conformed.');

        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456'])->assertSessionHasErrors('status');
    }

    public function test_only_review_holders_conform_and_never_their_own_batch(): void
    {
        $batch = $this->submittedBatch();
        $this->actingAs($this->assistant)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456'])->assertForbidden();

        $both = $this->user('Both', ['rh.housekeeping.submit', 'rh.housekeeping.review']);
        $this->actingAs($both)->post(route('rh.housekeeping.store'), ['hall' => 'BRH', 'date' => now()->previous('Tuesday')->toDateString(), 'room_id' => $this->r1->id, 'scores' => $this->scores()]);
        $own = RhHousekeepingBatch::create(['residence_hall' => 'GRH', 'batch_date' => $this->date, 'status' => 'submitted', 'submitted_by' => $both->id]);
        $this->actingAs($both)->post(route('rh.housekeeping.conform', $own->id), ['pin' => '123456'])->assertSessionHasErrors('status');
    }

    public function test_return_flags_only_the_named_rooms_and_reopens_them(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->chief)->post(route('rh.housekeeping.return', $batch->id), ['rooms' => [$this->r2->id => '  ']])->assertSessionHasErrors('rooms');
        $this->actingAs($this->chief)->post(route('rh.housekeeping.return', $batch->id), ['rooms' => [$this->r2->id => 'Floor still wet']])->assertSessionHasNoErrors();

        $this->assertSame('returned', $batch->fresh()->status);
        $this->assertTrue(RhHousekeepingCheck::where('rh_room_id', $this->r2->id)->first()->is_returned);
        $this->assertFalse(RhHousekeepingCheck::where('rh_room_id', $this->r1->id)->first()->is_returned);
        $this->assertTrue($this->assistant->notifications()->exists());

        // Only the returned room reopens
        $this->save($this->assistant, $this->r1, $this->scores(4))->assertSessionHasErrors('status');
        $this->submit($this->assistant)->assertSessionHasErrors('status');          // r2 not yet corrected

        $this->save($this->assistant, $this->r2, $this->scores(4))->assertSessionHasNoErrors();
        $this->submit($this->assistant)->assertSessionHasNoErrors();

        $batch->refresh();
        $this->assertSame('submitted', $batch->status);
        $this->assertSame(2, $batch->cycle);
        $this->assertEquals(48, (float) RhHousekeepingCheck::where('rh_room_id', $this->r2->id)->first()->total_score);

        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456'])->assertSessionHasNoErrors();
        $this->assertSame('conformed', $batch->fresh()->status);
    }

    public function test_review_page_shows_the_batch_to_the_chief_only(): void
    {
        $this->submittedBatch();

        $this->actingAs($this->chief)->get(route('rh.housekeeping.review', ['hall' => 'BRH', 'date' => $this->date]))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('ResidenceHall/Housekeeping/Review')
                ->where('batch.status', 'submitted')->has('rooms', 2)->has('pending', 1));

        $this->actingAs($this->assistant)->get(route('rh.housekeeping.review'))->assertForbidden();
    }

    // ── Weekly summary and print ─────────────────────────────────────────────

    public function test_weekly_summary_hides_drafts_and_shows_submitted_days(): void
    {
        $this->save($this->assistant, $this->r1, $this->scores());      // draft only

        $this->actingAs($this->assistant)->get(route('rh.housekeeping.weekly', ['hall' => 'BRH', 'date' => $this->date]))
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('week.rooms.0.days.0', null));

        $batch = $this->submittedBatch();
        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456']);

        $this->actingAs($this->assistant)->get(route('rh.housekeeping.weekly', ['hall' => 'BRH', 'date' => $this->date]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('week.rooms.0.days.0.total', 36)
                ->where('week.days.0.status', 'conformed')
                ->where('week.days.0.inspected_by', 'Mr. In-Charge')
                ->where('week.days.0.conformed_by', $this->chief->name)
                ->where('week.days.1.status', null));
    }

    public function test_weekly_pdf_renders_for_export_holders_only(): void
    {
        $batch = $this->submittedBatch();
        $this->actingAs($this->chief)->post(route('rh.housekeeping.conform', $batch->id), ['pin' => '123456']);

        $res = $this->actingAs($this->chief)->get(route('rh.housekeeping.pdf', ['hall' => 'BRH', 'date' => $this->date]));
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());

        $this->actingAs($this->assistant)->get(route('rh.housekeeping.pdf', ['hall' => 'BRH']))->assertForbidden();
    }

    // ── 8:00 AM reminder ─────────────────────────────────────────────────────

    public function test_missed_day_reminder_goes_to_the_chief_once_for_halls_with_no_submission(): void
    {
        $svc = app(HousekeepingChecklistService::class);

        $r = $svc->sendMissedReminder($this->date);
        $this->assertSame(1, $r['halls']);          // only BRH has rooms
        $this->assertSame(1, $r['notified']);
        Mail::assertQueued(RhHousekeepingBatchMail::class, fn ($m) => $m->recipient->is($this->chief));

        $again = $svc->sendMissedReminder($this->date);
        $this->assertSame(0, $again['notified'], 'Reminded once per hall per day.');
    }

    public function test_no_reminder_for_a_submitted_hall_or_a_weekend(): void
    {
        $svc = app(HousekeepingChecklistService::class);
        $this->submittedBatch();
        Mail::fake();

        $this->assertSame(0, $svc->sendMissedReminder($this->date)['notified']);
        $this->assertSame(0, $svc->sendMissedReminder(now()->previous('Sunday')->toDateString())['halls']);
        Mail::assertNothingQueued();
    }

    // ── Approvals Inbox ──────────────────────────────────────────────────────

    public function test_submitted_batch_appears_in_the_chiefs_inbox_only(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->chief)->get(route('approvals.inbox'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('tabs', function ($tabs) use ($batch) {
                $tab = collect($tabs)->firstWhere('type', 'rh_housekeeping_batches');

                return $tab && $tab['count'] === 1 && $tab['items'][0]['id'] === $batch->id
                    && str_contains($tab['items'][0]['view_url'], 'housekeeping/review');
            }));

        $this->actingAs($this->assistant)->get(route('approvals.inbox'))->assertForbidden();
    }

    public function test_chief_conforms_from_the_inbox_and_a_wrong_pin_changes_nothing(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->chief)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '000000'])->assertStatus(422);
        $this->assertSame('submitted', $batch->fresh()->status);

        $this->actingAs($this->chief)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '123456'])->assertRedirect();
        $this->assertSame('conformed', $batch->fresh()->status);

        $this->actingAs($this->chief)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '123456'])->assertStatus(409);
    }

    private function coverChief(User $delegate): void
    {
        $this->fakeEvidence();
        config(['delegation.honoured_types' => ['rh_housekeeping_batches']]);
        $r = $this->acceptedRequest($this->chief, $delegate, ['starts' => now()->toDateString()]);
        app(\App\Services\Delegation\DelegationRequestService::class)->approve($this->admin(), $r, null);
    }

    public function test_a_delegate_conforms_the_batch_as_themselves_with_their_own_pin(): void
    {
        $delegate = $this->user('Delegate', []);
        $this->coverChief($delegate);
        $batch = $this->submittedBatch();

        $this->actingAs($delegate)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '000000'])->assertStatus(422);
        $this->actingAs($delegate)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '123456'])->assertRedirect();

        $this->assertSame($delegate->id, (int) $batch->fresh()->reviewed_by);
        $this->assertSame(1, \App\Models\DelegationAction::where('delegate_id', $delegate->id)->count());
    }

    public function test_a_delegate_who_submitted_the_batch_cannot_review_it_by_proxy(): void
    {
        $this->coverChief($this->assistant);
        $batch = $this->submittedBatch();

        $this->actingAs($this->assistant)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '123456'])->assertForbidden();
        $this->assertNull($batch->fresh()->reviewed_by);
    }

    public function test_an_assistant_cannot_conform_through_the_inbox(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->assistant)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/approve", ['pin' => '123456'])->assertForbidden();
        $this->assertSame('submitted', $batch->fresh()->status);
    }

    public function test_bulk_approve_conforms_several_days_with_one_pin(): void
    {
        $a = $this->submittedBatch();
        $other = RhHousekeepingBatch::create(['residence_hall' => 'BRH', 'batch_date' => now()->previous('Tuesday')->toDateString(), 'status' => 'submitted', 'submitted_by' => $this->assistant->id]);

        $res = $this->actingAs($this->chief)->postJson('/inbox/bulk-approve', ['type' => 'rh_housekeeping_batches', 'ids' => [$a->id, $other->id], 'pin' => '123456'])->assertOk();

        $this->assertEqualsCanonicalizing([$a->id, $other->id], $res->json('approved'));
        $this->assertSame('conformed', $a->fresh()->status);
        $this->assertSame('conformed', $other->fresh()->status);
    }

    public function test_inbox_return_sends_every_room_back_with_the_reason(): void
    {
        $batch = $this->submittedBatch();

        $this->actingAs($this->chief)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/decline", ['reason' => ''])->assertStatus(422);
        $this->actingAs($this->chief)->postJson("/inbox/rh_housekeeping_batches/{$batch->id}/decline", ['reason' => 'Redo the inspection'])->assertRedirect();

        $this->assertSame('returned', $batch->fresh()->status);
        $this->assertSame(2, RhHousekeepingCheck::where('batch_id', $batch->id)->where('is_returned', true)->where('return_remarks', 'Redo the inspection')->count());
    }
}
