<?php

namespace Tests\Feature;

use App\Models\CsmResponse;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class CsmExportBlanksNAsTest extends TestCase
{
    use RefreshDatabase;

    private function csmViewer(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Evaluation Committee']);
        $permission = Permission::firstOrCreate(
            ['name' => 'csm.view'],
            ['module' => 'CSM', 'description' => 'View CSM Feedback dashboard, response list, and export reports'],
        );
        $role->permissions()->syncWithoutDetaching($permission);
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_export_blanks_na_sqd_cells_instead_of_writing_raw_6(): void
    {
        $viewer = $this->csmViewer();

        // Respondable target doesn't matter for this test (no relation is
        // dereferenced) — reuse the viewer's own User row to avoid pulling
        // in an unrelated model factory.
        CsmResponse::create([
            'respondable_type'    => User::class,
            'respondable_id'      => $viewer->id,
            'user_id'             => $viewer->id,
            'client_type'         => 'citizen',
            'region_of_residence' => 'Caraga',
            'date_of_transaction' => now()->toDateString(),
            'office_availed'      => 'Registrar',
            'service_availed'     => ['general'],
            'cc1'                 => 1,
            'sqd0' => 6, 'sqd1' => 5, 'sqd2' => 5, 'sqd3' => 4, 'sqd4' => 4,
            'sqd5' => 6, 'sqd6' => 5, 'sqd7' => 5, 'sqd8' => 4,
        ]);

        $response = $this->actingAs($viewer)->get(route('csm.export'));
        $response->assertOk();

        $path = $response->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();

        // Header row: ... CC1(J) CC2(K) CC3(L) SQD0(M) SQD1(N) SQD2(O) SQD3(P)
        // SQD4(Q) SQD5(R) SQD6(S) SQD7(T) SQD8(U) Avg SQD(V) ...
        $row = 2;
        $this->assertNull($sheet->getCell("M{$row}")->getValue(), 'sqd0 was N/A (6) and must export blank, not 6.');
        $this->assertNull($sheet->getCell("R{$row}")->getValue(), 'sqd5 was N/A (6) and must export blank, not 6.');
        $this->assertSame(5, $sheet->getCell("N{$row}")->getValue(), 'sqd1 is a real score and must pass through unchanged.');
        $this->assertSame(4, $sheet->getCell("P{$row}")->getValue(), 'sqd3 is a real score and must pass through unchanged.');

        // Avg SQD (column V) must already exclude the two N/A answers:
        // (5+5+4+4+5+5+4) / 7 = 4.57
        $this->assertEquals(4.57, (float) $sheet->getCell("V{$row}")->getValue());
    }
}
