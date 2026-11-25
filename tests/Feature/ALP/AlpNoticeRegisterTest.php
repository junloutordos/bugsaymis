<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ALP\AlpNoticeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The audit register of every ALP notice: filterable, read-only for auditors, printable on the letterhead. */
class AlpNoticeRegisterTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_current' => true, 'status' => 'active']);
        $this->manager = $this->user(['alp.manage']);
    }

    private function user(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'Role '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $name], ['module' => 'ALP', 'description' => $name])->id]);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    private function cycle(?User $coordinator = null, string $name = 'Club'): AlpProgramCycle
    {
        $program = AlpProgram::create(['code' => 'ALP-'.uniqid(), 'name' => $name.' '.uniqid(), 'status' => 'active']);

        return AlpProgramCycle::create(['alp_program_id' => $program->id, 'school_year_id' => $this->sy->id, 'status' => 'accredited', 'coordinator_id' => $coordinator?->id]);
    }

    private function notice(AlpProgramCycle $cycle, array $o = []): AlpNotice
    {
        return app(AlpNoticeService::class)->create($this->manager, array_merge([
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'body' => '',
            'memo_no' => 'OCD-2026-112', 'date_issued' => '2026-11-10', 'effective_from' => '2026-11-12', 'effective_to' => '2026-11-12', 'audience' => 'selected',
        ], $o), [$cycle->id]);
    }

    private function rows(User $user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('alp.notices.index', $query))->assertOk()->viewData('page')['props']['rows'];
    }

    public function test_an_auditor_sees_every_clubs_notices_read_only(): void
    {
        $a = $this->notice($this->cycle());
        $b = $this->notice($this->cycle(), ['title' => 'Other club']);

        $props = $this->actingAs($this->user(['alp.audit']))->get(route('alp.notices.index'))->assertOk()->viewData('page')['props'];

        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($props['rows'], 'id'));
        $this->assertSame('CID/ALP/Notices', $this->actingAs($this->user(['alp.audit']))->get(route('alp.notices.index'))->viewData('page')['component']);
    }

    public function test_a_club_coordinator_sees_only_their_own_clubs(): void
    {
        $coordinator = $this->user(['alp.view']);
        $mine = $this->notice($this->cycle($coordinator));
        $this->notice($this->cycle(), ['title' => 'Not mine']);

        $this->assertSame([$mine->id], array_column($this->rows($coordinator), 'id'));
    }

    public function test_someone_without_any_alp_permission_is_refused(): void
    {
        $this->actingAs(User::factory()->create())->get(route('alp.notices.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('alp.notices.pdf'))->assertForbidden();
    }

    public function test_filters_by_club_category_status_search_and_dates(): void
    {
        $one = $this->cycle(null, 'Robotics');
        $two = $this->cycle(null, 'Chess');
        $sus = $this->notice($one);
        $memo = $this->notice($two, ['category' => 'memo', 'title' => 'Budget memo', 'memo_no' => 'FAD-9', 'effective_from' => null, 'effective_to' => null, 'date_issued' => '2026-09-01']);
        $old = $this->notice($one, ['title' => 'Old one', 'memo_no' => 'OCD-1']);
        app(AlpNoticeService::class)->archive($old, $this->manager, 'Superseded');
        $auditor = $this->user(['alp.audit']);

        $ids = fn (array $q) => array_column($this->rows($auditor, $q), 'id');

        $this->assertEqualsCanonicalizing([$sus->id, $memo->id], $ids(['status' => 'published']));
        $this->assertSame([$old->id], $ids(['status' => 'archived']));
        $this->assertSame([$sus->id], $ids(['status' => 'published', 'cycle_id' => $one->id]));
        $this->assertSame([$memo->id], $ids(['category' => 'memo']));
        $this->assertSame([$memo->id], $ids(['q' => 'FAD-9']));
        $this->assertSame([$memo->id], $ids(['q' => 'budget']));
        // Dates: the suspension covers Nov 12; the memo has no effectivity so its date issued (Sep 1) counts.
        $this->assertSame([$sus->id], $ids(['status' => 'published', 'from' => '2026-11-11', 'to' => '2026-11-13']));
        $this->assertSame([$memo->id], $ids(['status' => 'published', 'from' => '2026-08-30', 'to' => '2026-09-02']));
    }

    public function test_the_register_pdf_is_a_pdf_and_respects_access(): void
    {
        $this->notice($this->cycle());
        $auditor = $this->user(['alp.audit']);

        $res = $this->actingAs($auditor)->get(route('alp.notices.pdf', ['status' => 'published']));

        $res->assertOk();
        $this->assertStringContainsString('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    // ── Posting from the register (the ALP Coordinator posts to all clubs without opening each one) ──

    /** The ALP Coordinator: holds the COORD-ALP designation this school year, with no ALP role beyond alp.view. */
    private function coordAlpHolder(): User
    {
        $user = $this->user(['alp.view']);
        $term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester', 'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $cat = DesignationCategory::firstOrCreate(['code' => 'ALA'], ['name' => 'ALA', 'is_active' => true]);
        $designation = Designation::firstOrCreate(['code' => 'COORD-ALP'], ['designation_category_id' => $cat->id, 'section_id' => null, 'name' => 'ALP Coordinator', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true]);
        $load = FacultyLoad::create(['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id]);
        LoadAssignment::create(['faculty_load_id' => $load->id, 'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $term->id, 'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3, 'description' => 'COORD-ALP', 'designation_id' => $designation->id]);

        return $user;
    }

    private function registerProps(User $user): array
    {
        return $this->actingAs($user)->get(route('alp.notices.index'))->assertOk()->viewData('page')['props'];
    }

    public function test_a_club_coordinator_can_post_only_to_their_own_clubs_from_the_register(): void
    {
        $coordinator = $this->user(['alp.view']);
        $mine = $this->cycle($coordinator);
        $this->cycle();

        $props = $this->registerProps($coordinator);

        $this->assertTrue($props['canPost']);
        $this->assertFalse($props['canPostToAll']);
        $this->assertSame([$mine->id], array_column($props['postableClubs'], 'id'));
    }

    public function test_the_coord_alp_designation_holder_posts_to_every_open_club_and_all_at_once(): void
    {
        $holder = $this->coordAlpHolder();
        $a = $this->cycle();
        $b = $this->cycle();
        $closed = $this->cycle();
        $closed->update(['status' => 'closed']);

        $props = $this->registerProps($holder);

        $this->assertTrue($props['canPost']);
        $this->assertTrue($props['canPostToAll']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($props['postableClubs'], 'id'));

        $res = $this->actingAs($holder)->postJson(route('alp.notices.store'), [
            'school_year_id' => $this->sy->id, 'category' => 'class_suspension', 'title' => 'Suspension of classes', 'memo_no' => 'OCD-1', 'date_issued' => '2026-11-10',
            'effective_from' => '2026-11-12', 'audience' => 'all', 'cycle_ids' => [],
        ]);
        $res->assertCreated();
        $this->assertCount(2, $res->json('notice.clubs'));
    }

    public function test_managers_can_post_to_all_but_auditors_cannot_post_at_all(): void
    {
        $this->cycle();
        $manager = $this->registerProps($this->user(['alp.manage']));
        $auditor = $this->registerProps($this->user(['alp.audit']));

        $this->assertTrue($manager['canPost']);
        $this->assertTrue($manager['canPostToAll']);
        $this->assertFalse($auditor['canPost']);
        $this->assertSame([], $auditor['postableClubs']);
    }

    public function test_the_register_shows_every_club_to_the_coord_alp_holder_even_without_a_cycle_assignment(): void
    {
        $holder = $this->coordAlpHolder();
        $notice = $this->notice($this->cycle());

        $this->assertSame([$notice->id], array_column($this->rows($holder), 'id'));
    }
}
