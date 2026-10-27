<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordExcelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\SCM\BuildsScmWorld;
use Tests\TestCase;

/**
 * The # column is the row's position in the order the viewer chose (A–Z, or Male then Female), numbered 1..N —
 * not the stored alphabetical sequence_number.
 */
class ClassRecordNumberingFollowsSortTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ClassRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $ids = [];
        foreach ([['AGUIRRE', 'F'], ['BRAVO', 'M'], ['CRUZ', 'F'], ['DELA', 'M']] as [$last, $sex]) {
            $ids[$this->makeScmStudent($last, 'Al', $sex)] = 80;
        }
        $this->record = $this->makeScmClassRecord('English 2', $ids);

        // stored sequence_number is alphabetical, as ResequenceStudents leaves it
        $quarter = ClassRecordQuarter::where('class_record_id', $this->record->id)->firstOrFail();
        foreach (ClassRecordStudent::where('class_record_quarter_id', $quarter->id)->orderBy('id')->get() as $i => $row) {
            [$last, $sex] = [['AGUIRRE', 'F'], ['BRAVO', 'M'], ['CRUZ', 'F'], ['DELA', 'M']][$i];
            $row->update(['family_name' => $last, 'given_name' => 'Al', 'sex' => $sex, 'sequence_number' => $i + 1]);
        }
    }

    private function viewer(?string $sort): User
    {
        return tap(User::factory()->create(), fn (User $u) => $u->forceFill(['student_list_sort' => $sort])->save());
    }

    /** @return array<int, array{0:mixed,1:mixed}> [# , family name] per data row of the quarter sheet */
    private function excelRows(User $viewer): array
    {
        $this->actingAs($viewer);
        $path = app(ClassRecordExcelService::class)->exportQuarter(ClassRecord::findOrFail($this->record->id), 1);
        $sheet = IOFactory::load($path)->getSheet(0);

        return array_map(fn ($r) => [$sheet->getCell("A{$r}")->getValue(), $sheet->getCell("B{$r}")->getValue()], range(13, 16));
    }

    public function test_male_female_mode_numbers_the_exported_rows_1_to_n_in_the_chosen_order(): void
    {
        $this->assertSame(
            [[1, 'BRAVO'], [2, 'DELA'], [3, 'AGUIRRE'], [4, 'CRUZ']],
            $this->excelRows($this->viewer('sex'))
        );
    }

    public function test_alphabetical_mode_numbers_are_unchanged(): void
    {
        $this->assertSame(
            [[1, 'AGUIRRE'], [2, 'BRAVO'], [3, 'CRUZ'], [4, 'DELA']],
            $this->excelRows($this->viewer('alpha'))
        );
    }

    public function test_the_roster_relation_follows_the_viewers_choice_and_the_stored_numbers_stay_alphabetical(): void
    {
        $quarter = ClassRecordQuarter::where('class_record_id', $this->record->id)->firstOrFail();

        $this->actingAs($this->viewer('sex'));
        $this->assertSame(['BRAVO', 'DELA', 'AGUIRRE', 'CRUZ'], $quarter->students()->pluck('family_name')->all());
        $this->assertSame([2, 4, 1, 3], $quarter->students()->pluck('sequence_number')->all());
    }
}
