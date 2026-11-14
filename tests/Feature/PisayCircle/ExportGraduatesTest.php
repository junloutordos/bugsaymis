<?php

namespace Tests\Feature\PisayCircle;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * pisay-circle:export-graduates writes the file that Pisay Circle (the alumni system) imports.
 * Graduation is decided by batch year, not by students.status, because status does not
 * reliably say who graduated (batch 2025 is Grade13, batch 2026 is Enrolled).
 */
class ExportGraduatesTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        // students is MyISAM (no transactions), so RefreshDatabase cannot undo rows. This is the scratch test database.
        DB::table('students')->delete();
        $this->path = sys_get_temp_dir().'/pc-graduates-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        DB::table('students')->delete();
        parent::tearDown();
    }

    private function student(array $attrs): int
    {
        return (int) DB::table('students')->insertGetId($attrs + ['lastname' => 'Test', 'firstname' => 'Student', 'status' => 'Enrolled']);
    }

    private function export(array $options = []): int
    {
        return Artisan::call('pisay-circle:export-graduates', ['batch' => 2026, '--campus-code' => 'CRC', '--path' => $this->path] + $options);
    }

    private function file(): array
    {
        return json_decode(file_get_contents($this->path), true);
    }

    public function test_exports_every_student_of_the_batch_who_is_not_inactive(): void
    {
        $enrolled = $this->student(['batch' => '2026', 'status' => 'Enrolled']);
        $grade13 = $this->student(['batch' => '2026', 'status' => 'Grade13']);
        $graduated = $this->student(['batch' => '2026', 'status' => 'Graduated']);
        $this->student(['batch' => '2026', 'status' => 'Inactive']);
        $this->student(['batch' => '2025', 'status' => 'Graduated']);

        $this->assertSame(0, $this->export());

        $file = $this->file();
        $this->assertSame('pisay-circle.graduates.v1', $file['format']);
        $this->assertSame('CRC', $file['campus_code']);
        $this->assertSame(2026, $file['batch']);
        $this->assertNotEmpty($file['exported_at']);
        $this->assertEqualsCanonicalizing([(string) $enrolled, (string) $grade13, (string) $graduated], array_column($file['graduates'], 'ref'));
    }

    public function test_maps_and_cleans_each_field(): void
    {
        $id = $this->student([
            'batch' => '2026', 'lastname' => 'DELA CRUZ', 'firstname' => 'JUAN', 'middlename' => 'REYES ',
            'sex' => 'Male', 'honors' => ' With High Honors ', 'birthday' => '2008-03-15', 'lrn' => '132290190084',
        ]);

        $this->export();

        $this->assertSame([
            'ref' => (string) $id, 'last_name' => 'DELA CRUZ', 'first_name' => 'JUAN', 'middle_name' => 'REYES',
            'sex' => 'M', 'honors' => 'With High Honors', 'birth_month' => '2008-03', 'lrn_last4' => '0084',
        ], $this->file()['graduates'][0]);
    }

    public function test_female_and_unknown_sex(): void
    {
        $this->student(['batch' => '2026', 'lastname' => 'A', 'sex' => 'Female']);
        $this->student(['batch' => '2026', 'lastname' => 'B', 'sex' => '']);

        $this->export();

        $bySurname = collect($this->file()['graduates'])->pluck('sex', 'last_name');
        $this->assertSame('F', $bySurname['A']);
        $this->assertNull($bySurname['B']);
    }

    public function test_treats_not_applicable_honors_as_none(): void
    {
        foreach (['N.A.', 'N.A', 'NA', 'N/A', 'None', ''] as $i => $honors) {
            $this->student(['batch' => '2026', 'lastname' => "H{$i}", 'honors' => $honors]);
        }

        $this->export();

        foreach ($this->file()['graduates'] as $g) {
            $this->assertNull($g['honors'], "honors for {$g['last_name']}");
        }
    }

    public function test_unusable_birthday_and_lrn_become_null(): void
    {
        foreach (['0000-00-00', '', 'garbage', '31/31/2008'] as $i => $birthday) {
            $this->student(['batch' => '2026', 'lastname' => "B{$i}", 'birthday' => $birthday, 'lrn' => $i === 0 ? '123' : '']);
        }
        $this->student(['batch' => '2026', 'lastname' => 'NullBday', 'birthday' => null, 'lrn' => null]);

        $this->export();

        foreach ($this->file()['graduates'] as $g) {
            $this->assertNull($g['birth_month'], "birth month for {$g['last_name']}");
            $this->assertNull($g['lrn_last4'], "LRN for {$g['last_name']}");
        }
    }

    public function test_reads_a_month_first_slash_birthday(): void
    {
        $this->student(['batch' => '2026', 'birthday' => '03/15/2008']);

        $this->export();

        $this->assertSame('2008-03', $this->file()['graduates'][0]['birth_month']);
    }

    public function test_requires_a_campus_code(): void
    {
        $this->student(['batch' => '2026']);

        $code = Artisan::call('pisay-circle:export-graduates', ['batch' => 2026, '--path' => $this->path]);

        $this->assertNotSame(0, $code);
        $this->assertFileDoesNotExist($this->path);
    }

    public function test_an_empty_batch_writes_no_file(): void
    {
        $this->student(['batch' => '2025']);

        $this->assertNotSame(0, $this->export());
        $this->assertFileDoesNotExist($this->path);
    }

    public function test_rejects_an_absurd_batch_year(): void
    {
        $this->assertNotSame(0, Artisan::call('pisay-circle:export-graduates', ['batch' => 1850, '--campus-code' => 'CRC', '--path' => $this->path]));
    }
}
