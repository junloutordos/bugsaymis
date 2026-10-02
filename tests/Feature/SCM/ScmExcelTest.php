<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ScmExcelTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    private int $bravo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $b = $this->bravo = $this->makeScmStudent('BRAVO', 'Bea', 'F');   // students is non-transactional: never look rows up by name
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 95, $b => 45]);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function load(): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $response = $this->actingAs($this->adviser)->get(route('scm.packets.xlsx', $this->packet));
        $response->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $path = sys_get_temp_dir().'/scm-test-'.uniqid().'.xlsx';
        file_put_contents($path, $response->streamedContent());

        return IOFactory::load($path);
    }

    public function test_one_sheet_per_document_with_the_template_names(): void
    {
        $book = $this->load();

        $this->assertSame(array_values(ScmDocuments::SHEET_NAMES), $book->getSheetNames());
    }

    public function test_grades_are_real_numbers_with_formats(): void
    {
        $sheet = $this->load()->getSheetByName('SoG');
        $found = null;
        foreach ($sheet->toArray(null, true, false, false) as $r => $row) {
            if (($row[1] ?? null) === 'ALPHA, AL X.' || str_contains((string) ($row[1] ?? ''), 'ALPHA')) {
                $found = $r + 1;
            }
        }

        $this->assertNotNull($found, 'student row present on SoG');
        $cell = $sheet->getCell('C'.$found);                                          // first subject column
        $this->assertIsNumeric($cell->getValue());
        $this->assertSame('0.000', $cell->getStyle()->getNumberFormat()->getFormatCode());
    }

    public function test_directors_list_sheet_only_has_qualifying_students(): void
    {
        $text = json_encode($this->load()->getSheetByName('DL')->toArray());

        $this->assertStringContainsString('ALPHA', $text);
        $this->assertStringNotContainsString('BRAVO', $text);
    }

    public function test_text_that_looks_like_a_formula_is_stored_as_text_and_never_crashes_the_export(): void
    {
        ScmNarrative::create([
            'packet_id' => $this->packet->id, 'student_id' => $this->bravo, 'kind' => 'anecdotal', 'subject_key' => '',
            'fields' => ['narrative' => '=1+1', 'status' => '= see attached'],
        ]);

        $sheet = $this->load()->getSheetByName('AnecRep');                                // the download must still succeed
        $types = [];
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if (in_array($cell->getValue(), ['=1+1', '= see attached'], true)) {
                    $types[$cell->getValue()] = $cell->getDataType();
                }
            }
        }

        $this->assertSame(['=1+1' => DataType::TYPE_STRING, '= see attached' => DataType::TYPE_STRING], $types);
    }

    public function test_other_sections_adviser_is_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->get(route('scm.packets.xlsx', $this->packet))->assertForbidden();
    }
}
