<?php

namespace Tests\Feature\ALP;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\TestCase;

/** SWR-2026-0084: the adviser hears of each signature, and only the person whose turn it is may return a package. */
class AlpPackageReviewTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase;
    use \Tests\Support\AssumesSignatureImage;

    private User $dsa;
    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeClub('pending_coordinator');

        $this->dsa = $this->user(['alp.view']);
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-07-06', 'end_date' => '2026-12-31', 'is_current' => true]);
        $category = DesignationCategory::firstOrCreate(['code' => 'SUPV'], ['name' => 'SUPV', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'ACIDSA'], ['designation_category_id' => $category->id, 'section_id' => null, 'name' => 'ACIDSA', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $this->dsa->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $this->dsa->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3, 'description' => 'ACIDSA', 'designation_id' => $designation->id]);

        $this->director = $this->user(['alp.view']);
        $this->director->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD'])->id);

        Notification::fake();
    }

    private function act(User $user, string $action, array $extra = ['pin' => '123456'])
    {
        return $this->actingAs($user)->post(route('alp.cycles.transition', $this->cycle->id), ['action' => $action] + $extra);
    }

    private function assertTold(User $user, string $status): void
    {
        Notification::assertSentTo($user, RequestStatusNotification::class, fn ($n) => $n->newStatus === $status);
    }

    public function test_viewing_the_package_page_changes_nothing(): void
    {
        $this->actingAs($this->coordinator)->get(route('alp.cycles.show', $this->cycle->id))->assertOk();

        $this->assertSame('pending_coordinator', $this->cycle->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_the_coordinators_signature_tells_the_adviser_and_the_acidsa(): void
    {
        $this->act($this->coordinator, 'review')->assertSessionHasNoErrors();

        $this->assertTold($this->adviser, 'Reviewed');
        $this->assertTold($this->dsa, 'Reviewed');
    }

    public function test_the_acidsas_signature_tells_the_adviser_and_the_director(): void
    {
        $this->cycle->update(['status' => 'reviewed']);

        $this->act($this->dsa, 'recommend')->assertSessionHasNoErrors();

        $this->assertTold($this->adviser, 'Recommended');
        $this->assertTold($this->director, 'Recommended');
    }

    public function test_the_coordinator_cannot_return_a_package_they_already_signed(): void
    {
        $this->cycle->update(['status' => 'reviewed']);

        $this->act($this->coordinator, 'return', ['remarks' => 'Changed my mind'])->assertForbidden();
        $this->assertSame('reviewed', $this->cycle->fresh()->status);
    }

    public function test_the_acidsa_returns_a_package_that_waits_for_them(): void
    {
        $this->cycle->update(['status' => 'reviewed']);

        $this->act($this->dsa, 'return', ['remarks' => 'Missing consent'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $this->cycle->fresh()->status);
    }

    public function test_only_the_director_returns_a_recommended_package(): void
    {
        $this->cycle->update(['status' => 'recommended']);

        $this->act($this->dsa, 'return', ['remarks' => 'No'])->assertForbidden();
        $this->act($this->director, 'return', ['remarks' => 'Fix the plan'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $this->cycle->fresh()->status);
    }

    public function test_the_page_offers_return_only_to_the_person_whose_turn_it_is(): void
    {
        $can = fn (User $user) => $this->actingAs($user)->get(route('alp.cycles.show', $this->cycle->id))->viewData('page')['props']['abilities']['return'];

        // The page itself needs a viewing permission beyond alp.view.
        $this->dsa->roles()->first()->permissions()->attach(\App\Models\Permission::firstOrCreate(['name' => 'alp.audit'], ['module' => 'ALP', 'description' => 'alp.audit'])->id);
        $this->dsa->unsetRelations();

        $this->assertTrue($can($this->coordinator));
        $this->assertFalse($can($this->dsa));

        $this->cycle->update(['status' => 'reviewed']);
        $this->assertFalse($can($this->coordinator));
        $this->assertTrue($can($this->dsa));
    }
}
