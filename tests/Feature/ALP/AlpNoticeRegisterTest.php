<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpProgram;
use App\Models\ALP\AlpProgramCycle;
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
}
