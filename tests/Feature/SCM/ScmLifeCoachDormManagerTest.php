<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\Documents\LowGradeSigners;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Report on Low Grade: the grade level's Life Coach and the Dorm Manager of each dormer student's sex sign it digitally. */
class ScmLifeCoachDormManagerTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    private array $pin = ['pin' => '123456'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $scores = [];
        foreach (range(1, 30) as $i) {
            $sid = $this->makeScmStudent('STUDENT'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Stu', $i % 2 ? 'M' : 'F');
            $this->enrollScm($sid);
            $scores[$sid] = 60 + $i;
        }
        $record = $this->makeScmClassRecord('Math 1', $scores);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $junior = User::factory()->create();
        $senior = User::factory()->create();
        ScmSignatory::create(['role_key' => 'student_conduct_officer', 'display_name' => 'LILY DALE M. SUBLA', 'title' => 'Student Conduct Officer', 'sort' => 4, 'user_id' => $junior->id, 'grade_min' => 7, 'grade_max' => 9]);
        ScmSignatory::create(['role_key' => 'student_conduct_officer_sh', 'base_role' => 'student_conduct_officer', 'display_name' => 'KEITH R. SALANG', 'title' => 'Student Conduct Officer', 'sort' => 5, 'user_id' => $senior->id, 'grade_min' => 10, 'grade_max' => 12]);
        ScmSignatory::create(['role_key' => 'sco_chair', 'display_name' => 'JESSEVIM R. GALEON', 'title' => 'SCO Chairperson', 'sort' => 6, 'mode' => 'manual']);
        foreach ([$this->adviser, $record->teacher] as $u) {
            $this->readyToSign($u);
        }
        $this->packet = $this->makeScmPacket();
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
        $this->actingAs($record->teacher)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
    }

    private function withEntries(array $entries): ScmPacket
    {
        $snap = $this->packet->fresh()->snapshot;
        $snap['documents']['low_grade_report'] = ['entries' => $entries, 'none' => $entries === []];
        $this->packet->forceFill(['snapshot' => $snap, 'status' => 'checked'])->save();

        return $this->packet->fresh();
    }

    private function entry(string $sex, bool $dormer, int $id = 1): array
    {
        return [
            'student_id' => $id, 'subject_key' => 'MATH 1', 'name' => 'X', 'sex' => $sex, 'dormer' => $dormer, 'subject' => 'Math 1',
            'present_grade' => 2.5, 'previous_grade' => 2.0, 'breakdown' => [], 'teachers' => [],
            'observable' => ['academic' => '', 'behavioral' => '', 'attendance' => ''], 'reasons' => '',
            'actions' => ['student' => '', 'teacher' => '', 'adviser' => '', 'life_coach' => '', 'dorm_manager' => ''],
            'needs_narrative' => false,
        ];
    }

    private function coach(): User
    {
        $u = User::factory()->create(['name' => 'Secaluya, Joanne N.']);
        $this->readyToSign($u);
        ScmSignatory::where('role_key', 'life_coach_g78')->update(['user_id' => $u->id]);

        return $u;
    }

    public function test_the_migration_seeds_life_coaches_by_grade_and_dorm_managers_by_sex(): void
    {
        $rows = ScmSignatory::whereIn('base_role', ['life_coach'])->orWhereIn('role_key', ['dorm_manager_male', 'dorm_manager_female'])->get()->keyBy('role_key');

        $this->assertSame([7, 8], [$rows['life_coach_g78']->grade_min, $rows['life_coach_g78']->grade_max]);
        $this->assertSame([9, 9], [$rows['life_coach_g9']->grade_min, $rows['life_coach_g9']->grade_max]);
        $this->assertSame([10, 11], [$rows['life_coach_g1011']->grade_min, $rows['life_coach_g1011']->grade_max]);
        $this->assertSame([12, 12], [$rows['life_coach_g12']->grade_min, $rows['life_coach_g12']->grade_max]);
        $this->assertNull($rows['dorm_manager_male']->grade_min);
        $this->assertSame('Dorm Manager', $rows['dorm_manager_female']->title);
    }

    public function test_the_migration_links_an_account_only_when_exactly_one_active_user_matches(): void
    {
        ScmSignatory::whereIn('role_key', ['life_coach_g78', 'life_coach_g12', 'life_coach_g9', 'dorm_manager_male'])->delete();
        $secaluya = User::factory()->create(['name' => 'Secaluya, Joanne N.']);
        User::factory()->create(['name' => 'Rosales, Lovely Jane L.']);
        User::factory()->create(['name' => 'Rosales, Lovely Jane L. (dup)']);   // ambiguous → stays unlinked

        (require base_path('database/migrations/2026_11_24_100000_seed_scm_life_coach_and_dorm_manager_signatories.php'))->up();

        $this->assertSame($secaluya->id, ScmSignatory::where('role_key', 'life_coach_g78')->value('user_id'));
        $this->assertSame($secaluya->id, ScmSignatory::where('role_key', 'life_coach_g12')->value('user_id'));   // same person, Grade 12 row
        $this->assertNull(ScmSignatory::where('role_key', 'life_coach_g9')->value('user_id'));
        $this->assertNull(ScmSignatory::where('role_key', 'dorm_manager_male')->value('user_id'));   // nobody matched
    }

    public function test_a_report_needs_the_life_coach_and_only_the_dorm_managers_of_dormer_students(): void
    {
        $vm = fn (array $entries) => ['documents' => ['low_grade_report' => ['entries' => $entries]]];

        $this->assertSame([], LowGradeSigners::needed($vm([])));
        $this->assertSame(['life_coach'], LowGradeSigners::needed($vm([$this->entry('M', false), $this->entry('F', false, 2)])));   // non-dormers: nobody
        $this->assertSame(['life_coach', 'dorm_manager_male'], LowGradeSigners::needed($vm([$this->entry('M', true), $this->entry('F', false, 2)])));
        $this->assertEqualsCanonicalizing(['life_coach', 'dorm_manager_male', 'dorm_manager_female'],
            LowGradeSigners::needed($vm([$this->entry('M', true), $this->entry('F', true, 2)])));
        $this->assertNull(LowGradeSigners::dormRole($this->entry('F', false)));
    }

    public function test_the_roster_lists_the_extra_roles_only_when_the_report_needs_them(): void
    {
        $this->coach();
        $svc = app(ScmSigningService::class);

        $none = collect($svc->roster($this->withEntries([])))->pluck('role_key');
        $this->assertNotContains('life_coach', $none);

        $roles = collect($svc->roster($this->withEntries([$this->entry('M', false)])))->pluck('role_key');
        $this->assertContains('life_coach', $roles);
        $this->assertNotContains('dorm_manager_male', $roles);   // non-dormer: no dorm manager

        $roles = collect($svc->roster($this->withEntries([$this->entry('M', true)])))->pluck('role_key');
        $this->assertContains('dorm_manager_male', $roles);
        $this->assertNotContains('dorm_manager_female', $roles);
    }

    public function test_the_life_coach_signs_once_and_it_counts_on_the_low_grade_page(): void
    {
        $coach = $this->coach();
        $packet = $this->withEntries([$this->entry('F', false)]);
        $svc = app(ScmSigningService::class);

        $this->assertContains('life_coach', $svc->rolesFor($coach, $packet));

        $this->actingAs($coach)->postJson(route('scm.packets.sign', $packet), $this->pin)->assertOk();

        $this->assertNotContains('life_coach', $svc->rolesFor($coach, $packet->fresh()));
        $signed = $svc->printData($packet->fresh());
        $this->assertArrayHasKey('life_coach', $signed);

        $pdf = app(ScmPdfService::class);
        $m = new \ReflectionMethod(ScmPdfService::class, 'signatureBlocks');
        $m->setAccessible(true);
        $vm = $packet->fresh()->snapshot;
        $keys = $pdf->pageSignatories($vm, 'low_grade_report', $m->invoke($pdf, $vm, 'low_grade_report', $signed, []));
        $this->assertContains('life_coach', $keys);
        $this->assertNotContains('dorm_manager_female', $keys);   // non-dormer
    }

    public function test_the_whole_report_renders_with_life_coach_and_dorm_manager_lines(): void
    {
        $coach = $this->coach();
        $packet = $this->withEntries([$this->entry('M', true), $this->entry('F', false, 2)]);
        $svc = app(ScmSigningService::class);
        $this->actingAs($coach)->postJson(route('scm.packets.sign', $packet), $this->pin)->assertOk();
        $packet = $packet->fresh();

        $bytes = app(ScmPdfService::class)->render($packet->snapshot, 'low_grade_report', $svc->printData($packet), $svc->footer($packet), []);

        $this->assertStringStartsWith('%PDF', $bytes);
    }
}
