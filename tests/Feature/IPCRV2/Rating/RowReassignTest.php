<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Mail\IpcrV2RowsToRateMail;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RowReassignTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $chief;
    private User $ratee;
    private User $old;
    private User $new;
    private IpcrV2Record $record;
    private $item;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $division = Division::create(['division_name' => 'CID', 'status' => 'active']);
        // The Division Chief is this employee's primary supervisor.
        $this->chief = $this->viewer('Chief', 'DivisionChief');
        $division->update(['division_chief_id' => $this->chief->id]);
        $this->ratee = $this->viewer('Ratee', 'Employee', ['division_id' => $division->id]);
        $this->old = $this->viewer('Old', 'Employee');
        $this->new = $this->viewer('New', 'Employee');
        $this->record = $this->record($this->ratee);
        $this->item = $this->support($this->record, ['rater_id' => $this->old->id, 'na_requested_by' => $this->old->id, 'na_reason' => 'x']);
    }

    private function viewer(string $name, string $role, array $attributes = []): User
    {
        $user = $this->withRole($this->person($name, $attributes + ['email' => strtolower($name) . '@crc.pshs.edu.ph']), $role);
        \App\Models\Role::where('name', $role)->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));

        return $user->fresh();
    }

    private function reassign(User $actor, ?User $to, string $reason = 'On leave')
    {
        return $this->actingAs($actor->fresh())->post(route('ipcr-v2.rating.reassign', ['support', $this->item->id]), ['user_id' => $to?->id, 'reason' => $reason]);
    }

    public function test_the_primary_supervisor_moves_a_waiting_row_to_someone_else(): void
    {
        $this->reassign($this->chief, $this->new)->assertSessionHasNoErrors();

        $item = $this->item->fresh();
        $this->assertSame($this->new->id, $item->rater_id);
        $this->assertNull($item->na_requested_by);
        $this->assertTrue(Mail::queued(IpcrV2RowsToRateMail::class, fn ($m) => $m->recipient->is($this->new))->isNotEmpty());
        $this->assertSame('On leave', AuditLog::where('action', 'ipcr.row.reassigned')->firstOrFail()->new_values['reason']);
        $this->actingAs($this->old)->put(route('ipcr-v2.rating.rate', ['support', $item->id]), ['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5])->assertForbidden();
    }

    public function test_an_administrator_can_too_and_nobody_else_can(): void
    {
        $this->reassign($this->old, $this->new)->assertForbidden();
        $this->reassign($this->ratee, $this->new)->assertForbidden();
        $this->reassign($this->viewer('Root', 'Administrator'), $this->new)->assertSessionHasNoErrors();
    }

    public function test_the_new_rater_must_be_someone_who_may_rate_it(): void
    {
        $gone = $this->person('Gone', ['status' => 'inactive']);

        foreach ([$this->ratee, $gone, $this->old] as $to) {
            $this->reassign($this->chief, $to)->assertSessionHasErrors('user_id');
        }
        $this->reassign($this->chief, $this->new, '')->assertSessionHasErrors('reason');
        $this->assertSame($this->old->id, $this->item->fresh()->rater_id);
    }

    public function test_a_rated_row_and_a_closed_period_cannot_be_reassigned(): void
    {
        $this->item->update(['na_requested_by' => null, 'quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'row_average' => 4, 'rated_at' => now()]);
        $this->reassign($this->chief, $this->new)->assertSessionHasErrors('user_id');

        $this->record->period->update(['status' => 'closed']);
        $this->reassign($this->chief, $this->new)->assertForbidden();
    }

    public function test_the_candidate_list_is_for_those_who_can_reassign(): void
    {
        $url = route('ipcr-v2.rating.raters', ['support', $this->item->id]);

        $this->actingAs($this->old)->getJson($url)->assertForbidden();
        $names = $this->actingAs($this->chief)->getJson($url)->assertOk()->json('*.name');
        $this->assertContains('New', $names);
        $this->assertNotContains('Ratee', $names);
    }

    public function test_parent_and_student_accounts_are_neither_offered_nor_accepted(): void
    {
        $parent = $this->withRole($this->person('A Parent', ['email' => 'p@example.com']), 'Parent');

        $this->assertNotContains('A Parent', $this->actingAs($this->chief)->getJson(route('ipcr-v2.rating.raters', ['support', $this->item->id]))->json('*.name'));
        $this->reassign($this->chief, $parent)->assertSessionHasErrors('user_id');
    }

    public function test_the_candidate_list_is_only_for_an_ipcr_open_for_rating(): void
    {
        $this->record->update(['status' => 'Targets Approved']);

        $this->actingAs($this->chief)->getJson(route('ipcr-v2.rating.raters', ['support', $this->item->id]))->assertForbidden();
    }

    public function test_the_previous_raters_remarks_do_not_pass_to_the_new_rater(): void
    {
        $this->item->update(['remarks' => 'my view', 'chair_remarks' => 'my view']);

        $this->reassign($this->chief, $this->new);

        $this->assertNull($this->item->fresh()->remarks);
        $this->assertNull($this->item->fresh()->chair_remarks);
    }
}
