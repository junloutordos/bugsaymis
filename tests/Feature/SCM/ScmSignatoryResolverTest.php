<?php

namespace Tests\Feature\SCM;

use App\Models\Role;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\PersonNameFormatter;
use App\Services\SCM\ScmSignatoryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmSignatoryResolverTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        foreach ([
            ['homeroom_coordinator', 'TYPED COORDINATOR', 'Homeroom Coordinator', 'auto'],
            ['registrar', 'TYPED REGISTRAR', 'Registrar', 'auto'],
            ['acid_aa', 'TYPED ACID AA', 'ACID for Academic Affairs', 'auto'],
            ['acid_sa', 'TYPED ACID SA', 'ACID for Student Affairs', 'auto'],
            ['ssd_chief', 'TYPED SSD', 'SSD Chief', 'auto'],
            ['cid_chief', 'TYPED CID', 'CID Chief', 'manual'],
            ['campus_director', 'TYPED DIRECTOR', 'Campus Director', 'auto'],
            ['sco_chair', 'TYPED CHAIR', 'Chairperson', 'auto'],
        ] as $i => [$key, $name, $title, $mode]) {
            ScmSignatory::create(['role_key' => $key, 'display_name' => $name, 'title' => $title, 'mode' => $mode, 'sort' => $i]);
        }
    }

    private function resolve(?int $sectionId = null): array
    {
        $rows = app(ScmSignatoryResolver::class)->resolve($sectionId ?? $this->section->id, $this->sy->id);

        return collect($rows)->keyBy('role_key')->all();
    }

    private function formal(User $u): string
    {
        return app(PersonNameFormatter::class)->formal($u);
    }

    public function test_designation_holders_replace_the_typed_names(): void
    {
        $aa = User::factory()->create();
        $sa = User::factory()->create();
        $ssd = User::factory()->create();
        $this->assignDesignation($aa, 'ACIDAA');
        $this->assignDesignation($sa, 'ACIDSA');
        $this->assignDesignation($ssd, 'SSD-Chief');

        $out = $this->resolve();

        $this->assertSame([$this->formal($aa), 'auto', 'ACID for Academic Affairs'], [$out['acid_aa']['name'], $out['acid_aa']['source'], $out['acid_aa']['title']]);
        $this->assertSame($this->formal($sa), $out['acid_sa']['name']);
        $this->assertSame($this->formal($ssd), $out['ssd_chief']['name']);
    }

    public function test_ssd_chief_falls_back_to_the_division_chief_and_campus_director_is_the_ocd_chief(): void
    {
        $ssd = User::factory()->create();
        $ocd = User::factory()->create();
        $this->makeDivision('SSD', $ssd);
        $this->makeDivision('OCD', $ocd);

        $out = $this->resolve();

        $this->assertSame($this->formal($ssd), $out['ssd_chief']['name']);
        $this->assertSame($this->formal($ocd), $out['campus_director']['name']);
    }

    public function test_homeroom_coordinator_is_resolved_per_grade_range(): void
    {
        $g78 = User::factory()->create();
        $g910 = User::factory()->create();
        $this->assignGradeWideCoordinator($g78, 'COORD-HRG7&8');
        $this->assignGradeWideCoordinator($g910, 'COORD-HRG9&10');
        $g9 = $this->makeScmSection(9);

        $this->assertSame($this->formal($g78), $this->resolve()['homeroom_coordinator']['name']);
        $this->assertSame($this->formal($g910), $this->resolve($g9->id)['homeroom_coordinator']['name']);
    }

    public function test_manual_rows_keep_the_typed_name_even_when_the_office_is_filled(): void
    {
        $cid = User::factory()->create();
        $this->assignDesignation($cid, 'CID-Chief');

        $row = $this->resolve()['cid_chief'];

        $this->assertSame(['TYPED CID', 'manual'], [$row['name'], $row['source']]);
    }

    public function test_unresolvable_rows_fall_back_to_the_typed_name(): void
    {
        $out = $this->resolve();

        $this->assertSame(['TYPED CHAIR', 'fallback'], [$out['sco_chair']['name'], $out['sco_chair']['source']]);   // no known source
        $this->assertSame(['TYPED ACID AA', 'fallback'], [$out['acid_aa']['name'], $out['acid_aa']['source']]);      // nobody holds ACIDAA
        $this->assertSame('fallback', $out['homeroom_coordinator']['source']);
    }

    public function test_registrar_resolves_only_when_exactly_one_user_holds_the_role(): void
    {
        $role = Role::create(['name' => 'Registrar']);
        $one = User::factory()->create(['status' => 'active']);
        $one->roles()->attach($role->id);

        $this->assertSame($this->formal($one), $this->resolve()['registrar']['name']);

        $two = User::factory()->create(['status' => 'active']);
        $two->roles()->attach($role->id);

        $this->assertSame(['TYPED REGISTRAR', 'fallback'], [$this->resolve()['registrar']['name'], $this->resolve()['registrar']['source']]);
    }

    public function test_the_packet_snapshot_carries_the_resolved_names(): void
    {
        $aa = User::factory()->create();
        $this->assignDesignation($aa, 'ACIDAA');
        $this->addSubjectItem('MATH 1', 'math 1');
        $packet = $this->makeScmPacket();

        $vm = app(\App\Services\SCM\ScmPacketService::class)->viewModel($packet);
        $names = collect($vm['signatories'])->pluck('name', 'role_key');

        $this->assertSame($this->formal($aa), $names['acid_aa']);
    }
}
