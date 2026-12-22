<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\AuditLog;
use App\Models\Division;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use App\Services\PerformanceManagement\CommitteeIpcrRatingService;
use Database\Seeders\IpcrV2PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RowRatingControllerTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;
    use RowRatingFixtures;

    private User $ratee;
    private User $rater;
    private User $chief;
    private IpcrV2Record $record;
    private IpcrV2SupportItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        app(IpcrV2PermissionSeeder::class)->run();
        $this->enableRowRaters();
        $division = Division::create(['division_name' => 'CID', 'status' => 'active']);
        $this->chief = $this->viewer('Chief');
        $division->update(['division_chief_id' => $this->chief->id]);
        $this->ratee = $this->viewer('Ratee', ['division_id' => $division->id]);
        // A coordinator: no ipcr.v2.approve permission.
        $this->rater = $this->viewer('Coordinator');
        $this->record = $this->record($this->ratee);
        $this->item = $this->support($this->record, ['rater_id' => $this->rater->id]);
    }

    private function viewer(string $name, array $attributes = []): User
    {
        $user = $this->withRole($this->person($name, $attributes + ['email' => strtolower($name) . '@crc.pshs.edu.ph']), 'Employee');
        $user->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.view')->pluck('id'));

        return $user->fresh();
    }

    private function rate(User $as, array $data = [], ?IpcrV2SupportItem $item = null)
    {
        return $this->actingAs($as)->put(route('ipcr-v2.rating.rate', ['support', ($item ?? $this->item)->id]), $data + ['quality_rating' => 5, 'efficiency_rating' => 4, 'timeliness_rating' => 3]);
    }

    public function test_the_assigned_rater_rates_without_the_approve_permission(): void
    {
        $this->rate($this->rater, ['remarks' => 'good'])->assertSessionHasNoErrors()->assertRedirect();

        $item = $this->item->fresh();
        $this->assertSame(4.0, (float) $item->row_average);
        $this->assertSame($this->rater->id, $item->rated_by_id);
        $this->assertNotNull($item->rated_at);
        $this->assertSame('good', $item->remarks);
    }

    public function test_nobody_else_can_rate_the_row(): void
    {
        foreach ([$this->viewer('Other'), $this->ratee, $this->chief] as $user) {
            $this->rate($user)->assertForbidden();
        }

        $this->assertNull($this->item->fresh()->row_average);
    }

    public function test_a_column_marked_not_applicable_needs_no_score_and_records_who(): void
    {
        $this->actingAs($this->rater)->put(route('ipcr-v2.rating.rate', ['support', $this->item->id]), [
            'na_columns' => ['efficiency'], 'quality_rating' => 5, 'timeliness_rating' => 4,
        ])->assertSessionHasNoErrors();

        $item = $this->item->fresh();
        $this->assertSame(4.5, (float) $item->row_average);
        $this->assertSame(['efficiency'], $item->na_columns);
        $this->assertSame($this->rater->id, $item->na_columns_by_id);
    }

    public function test_at_least_one_column_must_be_scored(): void
    {
        $this->rate($this->rater, ['na_columns' => ['quality', 'efficiency', 'timeliness']])->assertSessionHasErrors('na_columns');
    }

    public function test_a_student_evaluation_row_takes_only_efficiency_and_timeliness(): void
    {
        $core = $this->core($this->record, ['rater_id' => $this->rater->id, 'success_indicator' => 'Teaching Performance Evaluation Tool by Students', 'student_eval_q' => 5]);
        $core->forceFill(['student_eval_q' => 5])->save();

        $this->actingAs($this->rater)->put(route('ipcr-v2.rating.rate', ['core', $core->id]), ['quality_rating' => 1, 'efficiency_rating' => 4, 'timeliness_rating' => 4])
            ->assertSessionHasNoErrors();

        $this->assertNull($core->fresh()->getRawOriginal('quality_rating'));
        $this->assertSame(4, (int) $core->fresh()->getRawOriginal('efficiency_rating'));
        $this->actingAs($this->rater)->put(route('ipcr-v2.rating.rate', ['core', $core->id]), ['na_columns' => ['quality'], 'efficiency_rating' => 4, 'timeliness_rating' => 4])
            ->assertSessionHasErrors('na_columns');
    }

    public function test_a_whole_row_needs_a_reason_and_the_division_chiefs_confirmation(): void
    {
        $url = route('ipcr-v2.rating.na', ['support', $this->item->id]);
        $this->actingAs($this->rater)->post($url, [])->assertSessionHasErrors('reason');
        $this->actingAs($this->rater)->post($url, ['reason' => 'No activity this period'])->assertSessionHasNoErrors();
        $this->assertSame($this->rater->id, $this->item->fresh()->na_requested_by);

        $confirm = route('ipcr-v2.rating.na.confirm', ['support', $this->item->id]);
        $this->actingAs($this->rater)->post($confirm)->assertForbidden();
        $this->actingAs($this->chief)->post($confirm)->assertSessionHasNoErrors();

        $this->assertNotNull($this->item->fresh()->na_confirmed_at);
        $this->assertNull($this->item->fresh()->row_average);
    }

    public function test_the_ratee_cannot_confirm_their_own_not_applicable_row(): void
    {
        $this->record->user->division->update(['division_chief_id' => $this->ratee->id]);
        $this->item->update(['na_requested_by' => $this->rater->id, 'na_reason' => 'x']);

        $this->actingAs($this->ratee)->post(route('ipcr-v2.rating.na.confirm', ['support', $this->item->id]))->assertForbidden();
    }

    public function test_the_rater_can_withdraw_a_not_applicable_request(): void
    {
        $this->rate($this->rater);
        $this->actingAs($this->rater)->post(route('ipcr-v2.rating.na', ['support', $this->item->id]), ['reason' => 'x']);

        $this->actingAs($this->rater)->delete(route('ipcr-v2.rating.na.withdraw', ['support', $this->item->id]))->assertSessionHasNoErrors();

        $this->assertNull($this->item->fresh()->na_requested_by);
        $this->assertSame(4.0, (float) $this->item->fresh()->row_average);
    }

    public function test_not_applicable_can_be_switched_off(): void
    {
        $this->enableRowRaters(['ipcr.allow_not_applicable' => false]);

        $this->actingAs($this->rater)->post(route('ipcr-v2.rating.na', ['support', $this->item->id]), ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->rate($this->rater, ['na_columns' => ['quality']])->assertSessionHasErrors('na_columns');
    }

    public function test_rating_is_only_possible_while_submitted_for_rating(): void
    {
        $this->record->update(['status' => 'Targets Approved']);

        $this->rate($this->rater)->assertForbidden();
    }

    public function test_every_action_is_audited(): void
    {
        $this->rate($this->rater);
        $this->actingAs($this->rater)->post(route('ipcr-v2.rating.na', ['support', $this->item->id]), ['reason' => 'x']);
        $this->actingAs($this->chief)->post(route('ipcr-v2.rating.na.confirm', ['support', $this->item->id]));

        $this->assertSame(
            ['ipcr.row.rated', 'ipcr.row.na_requested', 'ipcr.row.na_confirmed'],
            AuditLog::where('action', 'like', 'ipcr.row.%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_the_division_chief_screen_no_longer_rates_these_rows(): void
    {
        $this->chief->roles()->first()->permissions()->syncWithoutDetaching(\App\Models\Permission::where('name', 'ipcr.v2.approve')->pluck('id'));
        $this->ratee->update(['supervisor_id' => null]);

        $this->actingAs($this->chief->fresh())->put(route('division-chief-ipcr-v2.rateSupportItem', [$this->record->id, $this->item->id]), [
            'quality_rating' => 1, 'efficiency_rating' => 1, 'timeliness_rating' => 1,
        ])->assertForbidden();

        $this->assertNull($this->item->fresh()->row_average);
    }

    public function test_the_committee_chair_screen_only_rates_when_the_chair_is_the_rows_rater(): void
    {
        $service = app(CommitteeIpcrRatingService::class);
        $function = \App\Models\EmployeeFunction::create([
            'user_id' => $this->ratee->id, 'academic_term_id' => $this->term()->id, 'function_type' => 'support', 'source_type' => 'load_assignment',
            'sync_source_key' => 'committee_assignment:999', 'label' => 'Committee', 'weight_mode' => 'auto', 'created_by' => $this->ratee->id,
        ]);
        $this->item->update(['employee_function_id' => $function->id]);
        $scores = ['quality_rating' => 4, 'efficiency_rating' => 4, 'timeliness_rating' => 4, 'remarks' => 'ok'];

        $this->assertThrows(fn () => $service->rate($this->item, $scores, $this->chief->id), \Symfony\Component\HttpKernel\Exception\HttpException::class);
        $rated = $service->rate($this->item->fresh(), $scores, $this->rater->id);

        $this->assertSame(4.0, (float) $rated->row_average);
        $this->assertSame('ok', $rated->chair_remarks);
    }

    public function test_scores_entered_before_the_rater_was_fixed_do_not_count(): void
    {
        $this->record->update(['status' => 'Targets Approved', 'rating_rules_version' => 1]);
        $item = $this->support($this->record, ['quality_rating' => 5, 'efficiency_rating' => 5, 'timeliness_rating' => 5, 'row_average' => 5]);

        app(\App\Services\IPCRV2\Rating\RaterAssignment::class)->assign($this->record->fresh());

        $this->assertNull($item->fresh()->row_average);
        $this->assertNull($item->fresh()->quality_rating);
    }
}
