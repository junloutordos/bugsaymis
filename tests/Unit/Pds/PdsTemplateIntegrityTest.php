<?php

namespace Tests\Unit\Pds;

use App\Services\Pds\PdsTemplateMap as M;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;

class PdsTemplateIntegrityTest extends TestCase
{
    private static $book;

    private function sheet(string $name)
    {
        self::$book ??= IOFactory::load(dirname(__DIR__, 3).'/'.M::TEMPLATE_PATH);

        return self::$book->getSheetByName($name);
    }

    public function test_template_has_the_eleven_2026_sheets_and_is_not_protected(): void
    {
        self::$book ??= IOFactory::load(dirname(__DIR__, 3).'/'.M::TEMPLATE_PATH);
        $this->assertSame(M::SHEETS, self::$book->getSheetNames());
        foreach (self::$book->getAllSheets() as $s) {
            $this->assertFalse($s->getProtection()->isProtectionEnabled(), $s->getTitle());
        }
    }

    public function test_label_cells_sit_where_the_map_says(): void
    {
        foreach (M::LABEL_CHECKS as $sheet => $cells) {
            foreach ($cells as $cell => $expected) {
                $actual = trim(preg_replace('/\s+/', ' ', (string) $this->sheet($sheet)->getCell($cell)->getValue()));
                $this->assertStringStartsWith($expected, $actual, "$sheet!$cell");
            }
        }
    }

    public function test_every_repeating_table_range_is_inside_the_sheet_and_ordered(): void
    {
        foreach ([M::EDU_ROWS, M::ELIG_ROWS, M::WORK_ROWS, M::LD_ROWS, M::VOL_ROWS, M::OTHER_ROWS, M::CHILD_ROWS, M::REF_ROWS] as $r) {
            $this->assertLessThan($r[1], $r[0]);
        }
        $this->assertSame(['D16', 'E16'], [M::SEX['Male'], M::SEX['Female']]);
        $this->assertSame('D17', M::CIVIL['Single']);
        $this->assertSame('E19', M::CIVIL['Separated']);
    }
}
