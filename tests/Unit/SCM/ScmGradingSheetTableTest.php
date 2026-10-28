<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\ScmDocumentTables;
use PHPUnit\Framework\TestCase;

class ScmGradingSheetTableTest extends TestCase
{
    private function doc(array $cells): array
    {
        return [
            'columns' => ['MATH 1', 'SCIENCE CORE', 'ELECTIVE'],
            'units' => ['MATH 1' => 1.0, 'SCIENCE CORE' => 1.7, 'ELECTIVE' => 1.3],
            'smct_labels' => ['MATH 1'],
            'males' => [['no' => 1, 'id' => 1, 'name' => 'BRAVO, Bea', 'cells' => $cells, 'smct' => 90.0, 'gwa' => 91.0, 'trunc' => 91.0]],
            'females' => [],
        ];
    }

    private function cell(?string $subject): array
    {
        return ['grade' => 90.0, 'compliance' => false, 'subject' => $subject];
    }

    public function test_units_row_and_subject_badges(): void
    {
        $table = ScmDocumentTables::build('grading_sheet', $this->doc([
            'MATH 1' => $this->cell('Mathematics 1 Level 2'),
            'SCIENCE CORE' => $this->cell('Physics 3 Level 2'),
            'ELECTIVE' => $this->cell('Elective: Computer Science 5'),
        ]), [])[0];

        $this->assertSame(['name' => 'Units', 's0' => '1', 's1' => '1.7', 's2' => '1.3'], $table['subheader']);

        $row = collect($table['rows'])->first(fn ($r) => isset($r['_tags']));
        $this->assertArrayNotHasKey('s0', $row['_tags']);
        $this->assertSame('PHYS 3', $row['_tags']['s1']['code']);
        $this->assertSame('CS5', $row['_tags']['s2']['code']);
        $this->assertSame('#dbeafe', $row['_tags']['s1']['bg']);
    }

    public function test_elective_code_comes_from_the_subjects_table_without_prefix_or_grade_suffix(): void
    {
        $doc = $this->doc([
            'MATH 1' => $this->cell(null), 'SCIENCE CORE' => $this->cell(null),
            'ELECTIVE' => $this->cell('Elective: Design and Make Technology'),
        ]);
        $doc['subject_codes'] = ['Elective: Design and Make Technology' => 'EL-DMT-G12'];

        $row = collect(ScmDocumentTables::build('grading_sheet', $doc, [])[0]['rows'])->first(fn ($r) => isset($r['_tags']));
        $this->assertSame('DMT', $row['_tags']['s2']['code']);
    }

    public function test_electives_get_distinct_colours_and_the_legend_lists_each_code_once(): void
    {
        $doc = $this->doc(['MATH 1' => $this->cell(null), 'SCIENCE CORE' => $this->cell('Chemistry 3 Level 2'), 'ELECTIVE' => $this->cell('Elective: Engineering')]);
        $doc['females'] = [['no' => 1, 'id' => 2, 'name' => 'ALFA, Al', 'cells' => [
            'MATH 1' => $this->cell(null), 'SCIENCE CORE' => $this->cell('Chemistry 3 Level 2'), 'ELECTIVE' => $this->cell('Elective: Agriculture'),
        ], 'smct' => 90.0, 'gwa' => 91.0, 'trunc' => 91.0]];

        $table = ScmDocumentTables::build('grading_sheet', $doc, [])[0];
        $legend = collect($table['legend'])->keyBy('group');

        $this->assertSame(['CHEM 3'], array_column($legend['Science Core']['items'], 'code'));
        $this->assertSame(['AGRI', 'ENGI'], array_column($legend['Elective']['items'], 'code'));
        $this->assertCount(2, array_unique(array_column($legend['Elective']['items'], 'bg')));
    }
}
