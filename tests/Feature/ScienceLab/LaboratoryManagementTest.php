<?php

namespace Tests\Feature\ScienceLab;

use App\Models\Building;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Room;
use App\Models\ScienceLab\ScienceLabProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SWR-2026-0004 — Laboratory Management > Laboratories: Building/Floor from the room record, SRS/SRA
 * in-charge, and a single validated Safety Documents PDF served through a gated route.
 */
class LaboratoryManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $srs;
    private User $sra;
    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');

        $this->manager = $this->userWithPermission('lab.manage');
        $this->srs = User::factory()->create(['name' => 'Chavez, Hernan', 'position' => 'Science Research Specialist I', 'emp_category' => 'Plantilla Non-Teaching']);
        $this->sra = User::factory()->create(['name' => 'San Miguel, Alexis', 'position' => 'Science Research Assistant', 'emp_category' => 'Plantilla Non-Teaching']);

        $building = Building::create(['name' => 'Science Building']);
        $this->room = Room::create(['name' => 'Chemistry Laboratory', 'code' => 'CHEM-1', 'building_id' => $building->id, 'floor' => 2, 'capacity' => 30]);
    }

    public function test_index_shows_building_and_floor_from_the_room_and_only_srs_sra_as_in_charge(): void
    {
        ScienceLabProfile::create(['room_id' => $this->room->id, 'in_charge_user_id' => $this->srs->id, 'status' => 'active']);
        $teacher = User::factory()->create(['name' => 'Teacher, Some', 'position' => 'SST I - English']);

        $this->actingAs($this->manager)->get(route('science-lab.laboratories.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ScienceLab/Laboratories')
                ->where('profiles.0.building', 'Science Building')
                ->where('profiles.0.floor', 2)
                ->where('profiles.0.in_charge_type', 'SRS')
                ->has('staff', 2)
                ->where('staff', fn ($staff) => collect($staff)->pluck('id')->sort()->values()->all() === collect([$this->srs->id, $this->sra->id])->sort()->values()->all())
                ->missing('units'));

        $this->assertNotContains($teacher->id, collect($this->actingAs($this->manager)->get(route('science-lab.laboratories.index'))->viewData('page')['props']['staff'])->pluck('id')->all());
    }

    public function test_a_laboratory_is_added_with_one_pdf_and_the_room_is_tagged(): void
    {
        $this->actingAs($this->manager)
            ->post(route('science-lab.laboratories.store'), [
                'room_id' => $this->room->id,
                'in_charge_user_id' => $this->sra->id,
                'safety_procedure_base64' => $this->pdfDataUri(),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Laboratory added.');

        $profile = ScienceLabProfile::firstOrFail();
        $this->assertSame($this->sra->id, $profile->in_charge_user_id);
        $this->assertStringEndsWith('.pdf', $profile->safety_procedure_path);
        Storage::disk('s3')->assertExists($profile->safety_procedure_path);
        $this->assertSame('Science Laboratory', $this->room->fresh()->room_type);
    }

    public function test_a_laboratory_can_be_added_without_unit_or_auh(): void
    {
        $this->actingAs($this->manager)
            ->post(route('science-lab.laboratories.store'), ['room_id' => $this->room->id])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('science_lab_profiles', 1);
    }

    public function test_non_pdf_uploads_are_rejected(): void
    {
        foreach ([
            'data:image/png;base64,'.base64_encode('png-bytes'),
            'data:application/pdf;base64,'.base64_encode('<html>not a pdf</html>'),
            'data:application/pdf;base64,@@@not-base64@@@',
            'just text',
        ] as $payload) {
            $this->actingAs($this->manager)
                ->post(route('science-lab.laboratories.store'), ['room_id' => $this->room->id, 'safety_procedure_base64' => $payload])
                ->assertSessionHasErrors('safety_procedure_base64');
        }

        $this->assertDatabaseCount('science_lab_profiles', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_pdf_over_10_mb_is_rejected(): void
    {
        $tooBig = 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 '.str_repeat('a', 10 * 1024 * 1024));

        $this->actingAs($this->manager)
            ->post(route('science-lab.laboratories.store'), ['room_id' => $this->room->id, 'safety_procedure_base64' => $tooBig])
            ->assertSessionHasErrors('safety_procedure_base64');

        $this->assertDatabaseCount('science_lab_profiles', 0);
    }

    public function test_in_charge_must_be_an_srs_or_sra(): void
    {
        $teacher = User::factory()->create(['position' => 'SST I - English']);

        $this->actingAs($this->manager)
            ->post(route('science-lab.laboratories.store'), ['room_id' => $this->room->id, 'in_charge_user_id' => $teacher->id])
            ->assertSessionHasErrors('in_charge_user_id');
    }

    public function test_uploading_again_replaces_and_deletes_the_old_pdf(): void
    {
        $profile = $this->profileWithPdf();
        $old = $profile->safety_procedure_path;

        $this->actingAs($this->manager)
            ->put(route('science-lab.laboratories.update', $profile), ['status' => 'active', 'safety_procedure_base64' => $this->pdfDataUri('v2')])
            ->assertSessionHasNoErrors();

        $profile->refresh();
        $this->assertNotSame($old, $profile->safety_procedure_path);
        Storage::disk('s3')->assertMissing($old);
        Storage::disk('s3')->assertExists($profile->safety_procedure_path);
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_editing_without_a_file_keeps_the_current_pdf(): void
    {
        $profile = $this->profileWithPdf();
        $path = $profile->safety_procedure_path;

        $this->actingAs($this->manager)
            ->put(route('science-lab.laboratories.update', $profile), ['status' => 'inactive', 'remarks' => 'Closed for repairs'])
            ->assertSessionHasNoErrors();

        $this->assertSame($path, $profile->fresh()->safety_procedure_path);
        Storage::disk('s3')->assertExists($path);
    }

    public function test_removing_a_laboratory_deletes_its_pdf(): void
    {
        $profile = $this->profileWithPdf();
        $path = $profile->safety_procedure_path;

        $this->actingAs($this->manager)->delete(route('science-lab.laboratories.destroy', $profile))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('science_lab_profiles', 0);
        Storage::disk('s3')->assertMissing($path);
    }

    public function test_safety_document_streams_inline_for_lab_users_only(): void
    {
        $profile = $this->profileWithPdf();
        $viewer = $this->userWithPermission('lab.view');

        $response = $this->actingAs($viewer)->get(route('science-lab.laboratories.safety-document', $profile));
        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('inline', $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));

        $this->actingAs(User::factory()->create())
            ->get(route('science-lab.laboratories.safety-document', $profile))
            ->assertForbidden();
    }

    public function test_safety_document_is_404_when_the_lab_has_none(): void
    {
        $profile = ScienceLabProfile::create(['room_id' => $this->room->id, 'status' => 'active']);

        $this->actingAs($this->manager)
            ->get(route('science-lab.laboratories.safety-document', $profile))
            ->assertNotFound();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function pdfDataUri(string $body = 'v1'): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n{$body}\n%%EOF");
    }

    private function profileWithPdf(): ScienceLabProfile
    {
        $this->actingAs($this->manager)->post(route('science-lab.laboratories.store'), [
            'room_id' => $this->room->id, 'safety_procedure_base64' => $this->pdfDataUri(),
        ])->assertSessionHasNoErrors();

        return ScienceLabProfile::firstOrFail();
    }

    private function userWithPermission(string $name): User
    {
        $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'Science Laboratory', 'description' => $name]);
        $role = Role::create(['name' => 'Lab Test '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user->fresh();
    }
}
