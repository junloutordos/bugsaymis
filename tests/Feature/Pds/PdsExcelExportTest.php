<?php

namespace Tests\Feature\Pds;

use App\Models\Pds;
use App\Models\User;
use App\Services\Pds\PdsExcelExporter;
use App\Services\Pds\PdsFormMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PdsExcelExportTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private function pds(): Pds
    {
        $pds = Pds::create(['user_id' => User::factory()->create()->id]);
        $pds->personalInfo()->create(['surname' => 'Dela Cruz', 'first_name' => 'Juan', 'date_of_birth' => '1990-02-01', 'sex_at_birth' => 'Male',
            'civil_status' => 'Married', 'citizenship_filipino' => 'Yes', 'citizenship_dual' => 'No', 'mobile_no' => '09171234567', 'residential_city' => 'Butuan']);
        $pds->familyBackground()->create(['spouse_surname' => 'Santos', 'father_surname' => 'Dela Cruz']);
        $pds->education()->create(['level' => 'College', 'school_name' => 'MSU', 'degree' => 'BS Bio', 'from' => '2008', 'to' => '2012']);
        $pds->workExperience()->create(['position' => 'Teacher III', 'agency' => 'PSHS-CRC', 'from_date' => '2020-06-01', 'to_present' => true,
            'monthly_salary' => 45000, 'salary_grade' => '17', 'salary_step' => '2', 'government_service' => 'Yes']);
        $pds->questions()->create(['q34a_third_degree' => 1, 'q34a_details' => 'Cousin']);

        return $pds;
    }

    private function build(Pds $pds, ?array $signature = null): array
    {
        $form = app(PdsFormMapper::class)->map($pds, $signature);
        $path = app(PdsExcelExporter::class)->build($form);
        $this->assertFileExists($path);
        $book = IOFactory::load($path);
        @unlink($path);

        return [$form, $book];
    }

    private function signature(): array
    {
        return ['token' => 'tok', 'signer' => 'Juan Dela Cruz', 'position' => 'Teacher III', 'signed_at' => 'Nov 24, 2026 · 4:00 PM',
            'signed_date' => '24/11/2026', 'image_data_uri' => 'data:image/png;base64,'.self::PNG, 'url' => 'https://example.test/verify/doc/pds/1', 'qr_svg_base64' => ''];
    }

    public function test_export_round_trips_every_mapped_cell(): void
    {
        [$form, $book] = $this->build($this->pds());
        $this->assertNotEmpty($form->cells['C1']);
        foreach ($form->cells as $sheet => $cells) {
            if (! in_array($sheet, $form->usedSheets, true)) {
                continue;
            }
            foreach ($cells as $cell => $value) {
                $this->assertSame($value, (string) $book->getSheetByName($sheet)->getCell($cell)->getValue(), "$sheet!$cell");
            }
        }
        $this->assertTrue($book->getSheetByName('C1')->getCell('E17')->getValue());
        $this->assertFalse($book->getSheetByName('C1')->getCell('D17')->getValue());
        $this->assertSame('PRESENT', $book->getSheetByName('C2')->getCell('C18')->getValue());
    }

    public function test_unused_continuation_sheets_are_removed(): void
    {
        [, $book] = $this->build($this->pds());
        $this->assertSame(['C1', 'C2', 'C3', 'C4'], $book->getSheetNames());
    }

    public function test_overflow_keeps_and_fills_the_work_continuation_sheet(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 30; $i++) {
            $pds->workExperience()->create(['position' => "Old job $i", 'agency' => 'X', 'from_date' => '1999-01-01', 'to_date' => '2000-01-01']);
        }
        [, $book] = $this->build($pds);
        $this->assertContains('C6_Work Exp cont.', $book->getSheetNames());
        $this->assertSame('Old job 24', $book->getSheetByName('C6_Work Exp cont.')->getCell('D7')->getValue());
    }

    public function test_empty_pds_exports_without_error(): void
    {
        [, $book] = $this->build(Pds::create(['user_id' => User::factory()->create()->id]));
        $this->assertSame(['C1', 'C2', 'C3', 'C4'], $book->getSheetNames());
    }

    /** @return list<int> number of pictures in each drawing part that has any */
    private function pictureCounts(Pds $pds, ?array $signature): array
    {
        $path = app(PdsExcelExporter::class)->build(app(PdsFormMapper::class)->map($pds, $signature));
        $zip = new \ZipArchive();
        $zip->open($path);
        $counts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^xl/drawings/drawing\d+\.xml$#', $zip->getNameIndex($i))) {
                $n = substr_count($zip->getFromIndex($i), '<xdr:pic>');
                if ($n > 0) {
                    $counts[] = $n;
                }
            }
        }
        $zip->close();
        @unlink($path);

        return $counts;
    }

    public function test_unsigned_export_has_no_pictures(): void
    {
        $this->assertSame([], $this->pictureCounts($this->pds(), null));
    }

    public function test_signed_export_stamps_signature_and_qr_on_each_of_the_four_pages(): void
    {
        $this->assertSame([2, 2, 2, 2], $this->pictureCounts($this->pds(), $this->signature()));

        [, $signed] = $this->build($this->pds(), $this->signature());
        $this->assertSame('24/11/2026', $signed->getSheetByName('C1')->getCell('L61')->getValue());
    }

    public function test_signed_export_also_stamps_the_continuation_sheet(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 30; $i++) {
            $pds->workExperience()->create(['position' => "Old job $i", 'agency' => 'X', 'from_date' => '1999-01-01', 'to_date' => '2000-01-01']);
        }
        $this->assertSame([2, 2, 2, 2, 2], $this->pictureCounts($pds, $this->signature()));

        [, $signed] = $this->build($pds, $this->signature());
        $this->assertSame('24/11/2026', $signed->getSheetByName('C6_Work Exp cont.')->getCell('I40')->getValue());
    }

    public function test_signed_export_package_is_structurally_valid(): void
    {
        $path = app(PdsExcelExporter::class)->build(app(PdsFormMapper::class)->map($this->pds(), $this->signature()), base64_decode(self::PNG));
        $zip = new \ZipArchive();
        $zip->open($path);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $names[] = $name;
            if (preg_match('#\.(xml|rels|vml)$#', $name)) {
                $dom = new \DOMDocument();
                $this->assertTrue(@$dom->loadXML($zip->getFromIndex($i)), "malformed: $name");
            }
        }
        // every image relationship points at a media part that exists, and png is a declared content type
        foreach ($names as $name) {
            if (preg_match('#^xl/drawings/_rels/.*\.rels$#', $name)) {
                preg_match_all('#Target="\.\./media/([^"]+)"#', $zip->getFromName($name), $m);
                foreach ($m[1] as $media) {
                    $this->assertContains("xl/media/$media", $names, "$name -> $media");
                }
            }
        }
        $this->assertMatchesRegularExpression('#Extension="png"#i', $zip->getFromName('[Content_Types].xml'));
        $zip->close();
        @unlink($path);
    }

    /** @return array<string,string> part name => contents for every ctrlProp / vml part of an export */
    private function controlParts(Pds $pds): array
    {
        $path = app(PdsExcelExporter::class)->build(app(PdsFormMapper::class)->map($pds));
        $zip = new \ZipArchive();
        $zip->open($path);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (preg_match('#^xl/(ctrlProps/.*\.xml|drawings/vmlDrawing\d+\.vml)$#', $n)) {
                $out[$n] = $zip->getFromIndex($i);
            }
        }
        $zip->close();
        @unlink($path);

        return $out;
    }

    public function test_native_checkbox_controls_carry_the_ticked_state(): void
    {
        $parts = $this->controlParts($this->pds()); // Male, Married, Filipino, Q34a=Yes are ticked
        $ctrl = array_filter($parts, fn ($v, $k) => str_contains($k, 'ctrlProps/'), ARRAY_FILTER_USE_BOTH);
        $ticked = array_filter($ctrl, fn ($x) => str_contains($x, 'checked="Checked"'));
        $links = array_map(fn ($x) => preg_match('/fmlaLink="([A-Z]+\d+)"/', $x, $m) ? $m[1] : '', $ticked);
        sort($links);
        foreach (['D16', 'E17', 'H3', 'J13'] as $on) {
            $this->assertContains($on, $links);
        }
        $this->assertNotContains('E16', $links);
        $this->assertNotContains('H8', $links, 'an unanswered question is ticked NO, never YES');
        $this->assertContains('J8', $links);

        $vmlTicks = 0;
        foreach ($parts as $k => $v) {
            $vmlTicks += substr_count($v, '<x:Checked>1</x:Checked>');
        }
        $this->assertGreaterThanOrEqual(4, $vmlTicks);
    }

    public function test_dual_citizenship_country_selects_the_dropdown_entry(): void
    {
        $pds = $this->pds();
        $pds->personalInfo()->update(['citizenship_filipino' => 'No', 'citizenship_dual' => 'Yes', 'citizenship_dual_type' => 'By Birth', 'citizenship_dual_country' => 'Japan']);
        $tpl = IOFactory::load(base_path('templates/pds_template2026.xlsx'))->getSheetByName('C1');
        $expected = null;
        for ($r = 11; $r <= 217; $r++) {
            if ($tpl->getCell("Q$r")->getValue() === 'Japan') {
                $expected = $r - 10;
            }
        }
        $this->assertNotNull($expected);

        [, $book] = $this->build($pds);
        $this->assertSame($expected, (int) $book->getSheetByName('C1')->getCell('J16')->getValue());
        $drop = array_values(array_filter($this->controlParts($pds), fn ($x) => str_contains($x, 'objectType="Drop"')));
        $this->assertStringContainsString('sel="'.$expected.'"', $drop[0]);
    }

    public function test_non_dual_citizen_leaves_the_country_cell_and_dropdown_empty(): void
    {
        $pds = $this->pds();
        $pds->personalInfo()->update(['citizenship_filipino' => 'Yes', 'citizenship_dual' => 'No', 'citizenship_dual_country' => null]);
        [, $book] = $this->build($pds);
        $this->assertNull($book->getSheetByName('C1')->getCell('J16')->getValue());
        $drop = array_values(array_filter($this->controlParts($pds), fn ($x) => str_contains($x, 'objectType="Drop"')));
        $this->assertStringContainsString('sel="0"', $drop[0]);
    }

    public function test_photo_is_embedded_on_c4(): void
    {
        $path = app(PdsExcelExporter::class)->build(app(PdsFormMapper::class)->map($this->pds()), base64_decode(self::PNG));
        $zip = new \ZipArchive();
        $zip->open($path);
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (preg_match('#^xl/drawings/drawing\d+\.xml$#', $zip->getNameIndex($i))) {
                $total += substr_count($zip->getFromIndex($i), '<xdr:pic>');
            }
        }
        $zip->close();
        @unlink($path);
        $this->assertSame(1, $total);
    }

    public function test_export_route_serves_the_2026_workbook_to_the_owner_and_403s_a_stranger(): void
    {
        $pds = $this->pds();
        $owner = User::find($pds->user_id);

        $res = $this->actingAs($owner)->get(route('pds.export', $pds))->assertOk();
        $this->assertStringContainsString('PDS_CSForm212_2026_'.$pds->id.'.xlsx', $res->headers->get('content-disposition'));

        $this->actingAs(User::factory()->create())->get(route('pds.export', $pds))->assertForbidden();
    }
}
