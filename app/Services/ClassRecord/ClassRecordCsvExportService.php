<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterRating as Rating;
use App\Models\ClassRecord\ClassRecordScore;
use App\Services\SCM\ScmComputeService;
use Illuminate\Support\Facades\DB;

/**
 * Per-quarter CSV handed to the PSHS system: student_no, name (reference only), grade, a–g character
 * ratings, remarks. Only an approved quarter exports. Ratings are the mode across every teacher on
 * the record, with the same E → VG → NI tie rule the SCM packet uses.
 */
class ClassRecordCsvExportService
{
    public const HEADER = ['student_no', 'name', 'grade', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'remarks'];

    public function __construct(
        private readonly ClassRecordQuarterGradesService $grades,
        private readonly QuarterApprovalService $approvals,
        private readonly ScmComputeService $scm,
    ) {}

    /** @return array{filename:string, content:string} */
    public function build(ClassRecord $record, int $quarterNo): array
    {
        $state = $this->approvals->stateMap([$record])[$record->id][$quarterNo] ?? 'draft';
        abort_unless($state === 'approved', 422, "Quarter {$quarterNo} is not approved yet — the CSV can only be exported once the CID Chief has approved it.");

        $result = $this->grades->compute($record, $quarterNo);
        abort_if(($result['gradingMode'] ?? null) === 'compliance', 422, 'This record is graded by compliance, so there is no numeric grade to export.');

        $quarter = $record->quarters()->where('quarter', $quarterNo)->firstOrFail();
        $students = $quarter->students()->where('is_active', true)->orderBy('sequence_number')->get();
        $ids = $students->pluck('id')->all();

        $finals = collect($result['students'] ?? [])->keyBy('studentId');
        $scored = ClassRecordScore::whereIn('class_record_student_id', $ids)->whereNotNull('score')
            ->distinct()->pluck('class_record_student_id')->flip();
        $studentNos = DB::table('students')->whereIn('id', $students->pluck('student_id')->filter()->all())
            ->pluck('pisaysystemID', 'id');
        $ratings = $this->consolidatedRatings($record, $quarter->id, $ids);

        $rows = [self::HEADER];
        foreach ($students as $s) {
            $final = $scored->has($s->id) ? ($finals->get($s->id)['runningGrade'] ?? null) : null;
            $rows[] = array_merge(
                [
                    (string) ($studentNos[$s->student_id] ?? ''),
                    $this->safe($s->full_name),
                    $final === null ? '' : number_format((float) $final, 2, '.', ''),
                ],
                $ratings[$s->id] ?? array_fill(0, 7, ''),
                [''],   // remarks: optional, left for the receiving system
            );
        }

        return ['filename' => $this->filename($record, $quarterNo), 'content' => $this->toCsv($rows)];
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int,list<string>> class_record_students.id => [a..g], '' where nobody rated
     */
    private function consolidatedRatings(ClassRecord $record, int $quarterId, array $studentIds): array
    {
        $byStudent = Rating::where('class_record_quarter_id', $quarterId)
            ->whereIn('rater_id', $record->allTeacherIds())
            ->whereIn('class_record_student_id', $studentIds)
            ->get()->groupBy('class_record_student_id');

        $out = [];
        foreach ($byStudent as $studentId => $rows) {
            foreach (array_values(Rating::TRAIT_COLUMNS) as $i => $column) {
                $out[$studentId][$i] = (string) $this->scm->characterTraitSummary($rows->pluck($column)->filter()->all())['mode'];
            }
        }

        return $out;
    }

    /** Stop spreadsheet apps from running a cell that starts like a formula. */
    private function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function filename(ClassRecord $record, int $quarterNo): string
    {
        $subject = preg_replace('/[^A-Za-z0-9_-]/', '_', $record->subject_name);
        $section = preg_replace('/[^A-Za-z0-9_-]/', '_', $record->year_level_section);
        $sy = str_replace('-', '_', $record->school_year);

        return "{$subject}_{$section}_Q{$quarterNo}_{$sy}.csv";
    }

    /** UTF-8 with a BOM so Excel keeps Ñ and accents intact. */
    private function toCsv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($h, $row, ',', '"', '', "\r\n");
        }
        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);

        return "\xEF\xBB\xBF".$csv;
    }
}
