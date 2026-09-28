<?php

namespace Tests\Feature\Students;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class StudentsExportAddressColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_includes_address_columns(): void
    {
        SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            'is_current' => true, 'status' => 'active',
        ]);

        DB::table('students')->insert([
            'lastname' => 'Dela Cruz', 'firstname' => 'Juan', 'middlename' => null,
            'sex' => 'Male', 'status' => 'active',
            'houseno' => '123', 'barangay' => 'Ambago', 'municipal' => 'Butuan City',
            'province' => 'Agusan del Norte', 'region' => 'Region XIII', 'zipcode' => '8600',
        ]);

        $response = $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
            ->get(route('students.export', ['status' => 'all']));

        $response->assertOk();

        $spreadsheet = IOFactory::load($response->getFile()->getPathname());
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame('House No.', $sheet->getCell('K3')->getValue());
        $this->assertSame('Barangay', $sheet->getCell('L3')->getValue());
        $this->assertSame('Municipality/City', $sheet->getCell('M3')->getValue());
        $this->assertSame('Province', $sheet->getCell('N3')->getValue());
        $this->assertSame('Region', $sheet->getCell('O3')->getValue());
        $this->assertSame('Zip Code', $sheet->getCell('P3')->getValue());

        // Find our student's row by name rather than assuming row 4 — the
        // legacy `students` table is MyISAM (no transactional rollback), so
        // other test classes' rows can persist across a single test-process
        // run and shift row positions. Matching by name keeps this assertion
        // correct regardless of what else is in the table.
        $row = null;
        foreach ($sheet->getRowIterator(4) as $candidate) {
            $rowIndex = $candidate->getRowIndex();
            if ($sheet->getCell("A{$rowIndex}")->getValue() === 'Dela Cruz'
                && $sheet->getCell("B{$rowIndex}")->getValue() === 'Juan') {
                $row = $rowIndex;
                break;
            }
        }
        $this->assertNotNull($row, 'Expected to find the Dela Cruz, Juan row in the export.');

        // PhpSpreadsheet's fromArray() auto-coerces purely-numeric strings to numbers
        // (same behavior already relied on elsewhere, e.g. EnrollmentDataExportTest's
        // grade-level assertion) — a numeric house number like "123" round-trips as an int.
        $this->assertSame(123, $sheet->getCell("K{$row}")->getValue());
        $this->assertSame('Ambago', $sheet->getCell("L{$row}")->getValue());
        $this->assertSame('Butuan City', $sheet->getCell("M{$row}")->getValue());
        $this->assertSame('Agusan del Norte', $sheet->getCell("N{$row}")->getValue());
        $this->assertSame('Region XIII', $sheet->getCell("O{$row}")->getValue());
        $this->assertSame(8600, $sheet->getCell("P{$row}")->getValue());
    }
}
