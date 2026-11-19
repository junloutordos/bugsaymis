<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\HazardEmployeeStatement;
use App\Models\HR\HazardStatementMessage;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HR\HazardStatementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Employee-facing Hazard Pay statement endpoints (/my-hazard). */
class MyHazardControllerTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        $u = User::factory()->create([
            'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999),
        ]);
        DtrRecord::create([
            'user_id' => $u->id, 'work_date' => '2026-07-01', 'attendance_status' => 'present', 'day_type' => 'regular',
            'time_in_am' => '07:30:00', 'time_out_pm' => '16:30:00', 'hours_worked' => 8,
        ]);

        return $u;
    }

    /** @return array{0: User, 1: User, 2: HazardEmployeeStatement, 3: HazardEmployeeStatement} */
    private function setUpPublished(): array
    {
        $a = $this->employee();
        $b = $this->employee();
        $review = app(HazardStatementService::class)->publish(User::factory()->create(['status' => 'active']), '2026-07-01', '2026-07-31');

        return [$a, $b, $review->statements()->where('user_id', $a->id)->first(), $review->statements()->where('user_id', $b->id)->first()];
    }

    private function dataUri(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    }

    public function test_owner_sees_statement_and_it_is_marked_viewed(): void
    {
        [$a, , $sa] = $this->setUpPublished();

        $this->actingAs($a)->get(route('my-hazard.show', $sa))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Hazard/MyStatement')
                ->where('statement.id', $sa->id)
                ->where('statement.window_open', true)
                ->has('statement.row.daily'));

        $this->assertSame(HazardEmployeeStatement::VIEWED, $sa->fresh()->status);
    }

    public function test_index_redirects_to_the_latest_statement(): void
    {
        [$a, , $sa] = $this->setUpPublished();

        $this->actingAs($a)->get(route('my-hazard.index'))->assertRedirect(route('my-hazard.show', $sa));
    }

    public function test_other_employee_gets_404_on_show_confirm_concern_reply_and_evidence(): void
    {
        Storage::fake('s3');
        [$a, $b, $sa] = $this->setUpPublished();
        app(HazardStatementService::class)->raiseConcern($sa, $a, 'I was in campus all day on this date.', ['2026-07-01'], $this->dataUri());
        $messageId = $sa->messages()->first()->id;

        $this->actingAs($b)->get(route('my-hazard.show', $sa))->assertNotFound();
        $this->actingAs($b)->post(route('my-hazard.confirm', $sa))->assertNotFound();
        $this->actingAs($b)->postJson(route('my-hazard.concern', $sa), ['body' => 'Not my statement at all.', 'days' => ['2026-07-01']])->assertNotFound();
        $this->actingAs($b)->postJson(route('my-hazard.reply', $sa), ['body' => 'Hello there'])->assertNotFound();
        $this->actingAs($b)->get(route('my-hazard.evidence', [$sa, $messageId]))->assertNotFound();
        $this->assertSame(HazardEmployeeStatement::CONCERN, $sa->fresh()->status);
    }

    public function test_confirm_works_for_the_owner(): void
    {
        [$a, , $sa] = $this->setUpPublished();

        $this->actingAs($a)->post(route('my-hazard.confirm', $sa))->assertRedirect();

        $this->assertSame(HazardEmployeeStatement::CONFIRMED, $sa->fresh()->status);
    }

    public function test_concern_json_with_base64_evidence_stores_to_s3(): void
    {
        Storage::fake('s3');
        [$a, , $sa] = $this->setUpPublished();

        $this->actingAs($a)->postJson(route('my-hazard.concern', $sa), [
            'body' => 'Gate pass was not used that day.', 'days' => ['2026-07-01'], 'evidence_base64' => $this->dataUri(),
        ])->assertOk()->assertJson(['ok' => true]);

        Storage::disk('s3')->assertExists($sa->messages()->first()->evidence_key);
    }

    public function test_bad_concern_is_a_422_with_a_message(): void
    {
        [$a, , $sa] = $this->setUpPublished();

        $this->actingAs($a)->postJson(route('my-hazard.concern', $sa), ['body' => 'short', 'days' => ['2026-07-01']])
            ->assertStatus(422)->assertJsonStructure(['message']);
    }

    public function test_evidence_proxy_streams_to_owner_and_hazard_viewer_only(): void
    {
        Storage::fake('s3');
        [$a, $b, $sa] = $this->setUpPublished();
        app(HazardStatementService::class)->raiseConcern($sa, $a, 'I was in campus all day on this date.', ['2026-07-01'], $this->dataUri());
        $message = $sa->messages()->first();

        $this->actingAs($a)->get(route('my-hazard.evidence', [$sa, $message->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'");

        $role = Role::create(['name' => 'R_'.uniqid()]);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'hazard.view'], ['module' => 'HR', 'description' => 'x'])->id);
        $viewer = User::factory()->create(['status' => 'active']);
        $viewer->roles()->attach($role->id);
        $this->actingAs($viewer->fresh())->get(route('my-hazard.evidence', [$sa, $message->id]))->assertOk();

        $this->actingAs($b)->get(route('my-hazard.evidence', [$sa, $message->id]))->assertNotFound();
    }

    public function test_response_props_contain_no_peso_or_salary_fields(): void
    {
        [$a, , $sa] = $this->setUpPublished();

        $json = json_encode($this->actingAs($a)->get(route('my-hazard.show', $sa))->viewData('page')['props']);

        $this->assertStringNotContainsString('₱', $json);
        $this->assertDoesNotMatchRegularExpression('/"(amount|salary|peso)[a-z_]*"/i', $json);
    }

    public function test_nav_flag_true_only_for_employees_with_a_statement(): void
    {
        [$a, , $sa] = $this->setUpPublished();
        $other = $this->employee();

        $this->actingAs($a)->get(route('my-hazard.show', $sa))->assertInertia(fn ($p) => $p->where('hasHazardStatement', true));
        $this->actingAs($other)->get(route('my-hazard.index'))->assertInertia(fn ($p) => $p->where('hasHazardStatement', false)->where('statement', null));
    }

    public function test_refused_confirm_returns_the_message_in_the_global_error_bag(): void
    {
        [$a, , $sa] = $this->setUpPublished();
        $sa->review->update(['employee_review_closed_at' => now(), 'status' => 'draft']);

        $this->actingAs($a)->post(route('my-hazard.confirm', $sa))->assertSessionHasErrors('_error');
        $this->assertSame(HazardEmployeeStatement::SENT, $sa->fresh()->status);
    }

    public function test_confirm_concern_and_reply_are_blocked_while_viewing_as_someone(): void
    {
        foreach (['my-hazard.confirm', 'my-hazard.concern', 'my-hazard.reply'] as $name) {
            $this->assertContains($name, config('impersonation.blocked_routes'), "$name must not run while viewing as someone");
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name));
        }
    }
}
