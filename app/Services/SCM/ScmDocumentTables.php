<?php

namespace App\Services\SCM;

use App\Support\StudentOrder;

class ScmDocumentTables
{
    public static function forViewModel(array $vm): array
    {
        $out = [];
        foreach (ScmDocuments::ORDER as $key) {
            if (isset($vm['documents'][$key])) {
                $out[$key] = self::build($key, $vm['documents'][$key], $vm['meta']);
            }
        }

        return $out;
    }

    public static function build(string $key, array $doc, array $meta): array
    {
        return match ($key) {
            'class_profile' => self::classProfile($doc),
            'attendance_graph' => self::attendanceGraph($doc),
            'attendance_infraction' => self::attendanceInfraction($doc),
            'attendance_summary' => self::attendanceSummary($doc),
            'unexcused_summary' => self::unexcusedSummary($doc),
            'grading_sheet' => self::gradingSheet($doc),
            'directors_list' => self::directorsList($doc),
            'low_grade_summary' => self::lowGradeSummary($doc),
            'low_grade_report' => self::lowGradeReport($doc),
            'smct_gwa_summary' => self::smctGwaSummary($doc),
            'anecdotal_report' => self::anecdotalReport($doc),
            'academic_behavior_summary' => self::academicBehaviorSummary($doc),
            'character_rating' => self::characterRating($doc),
            default => [],
        };
    }

    public static function format(string $type, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '✓' : '';
        }
        if (is_string($value)) {
            return $value;
        }

        return match ($type) {
            'g2', 'pts' => number_format($value, 2, '.', ''),
            'pct' => number_format($value * 100, 1, '.', '').'%',
            default => (string) $value,
        };
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private static function col(string $key, string $label, string $type = 'text', ?string $align = null): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'align' => $align ?? ($type === 'text' ? 'left' : 'right')];
    }

    /** Grades are shown truncated (never rounded up) to 2 decimals. */
    public static function truncGrade(float|int $value): float
    {
        return floor(round($value * 100, 6)) / 100;
    }

    /** Truncated 2-decimal text for grades embedded in sentences and PDF-only views. */
    public static function gradeText(float|int|string|null $value): string
    {
        return $value === null || $value === '' ? '' : number_format(self::truncGrade((float) $value), 2, '.', '');
    }

    private static function table(array $columns, array $rows, ?string $title = null, array $notes = [], bool $dense = false): array
    {
        $gradeKeys = array_column(array_filter($columns, fn ($c) => $c['type'] === 'g2'), 'key');
        if ($gradeKeys) {
            foreach ($rows as &$row) {
                foreach ($gradeKeys as $k) {
                    if (isset($row[$k]) && (is_int($row[$k]) || is_float($row[$k]))) {
                        $row[$k] = self::truncGrade($row[$k]);
                    }
                }
            }
            unset($row);
        }

        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'notes' => $notes, 'dense' => $dense];
    }

    /**
     * Student rows split under MALE / FEMALE headings (this table's default), or — when the viewer chose A–Z
     * on the sort toggle, or $default is 'alpha' — one alphabetical list renumbered 1..N.
     * Decided at render time, so frozen packet snapshots follow the viewer's choice too.
     *
     * @param callable(array):array $map
     */
    private static function sexRows(array $males, array $females, callable $map, string $default = StudentOrder::SEX): array
    {
        if (! StudentOrder::bySex($default)) {
            $students = [...$males, ...$females];
            usort($students, fn ($a, $b) => strcmp(StudentOrder::nameKey($a['name']), StudentOrder::nameKey($b['name'])));
            foreach ($students as $i => &$student) {
                if (array_key_exists('no', $student)) {
                    $student['no'] = $i + 1;
                }
            }
            unset($student);

            return array_map($map, $students);
        }

        return [
            ...($males ? [['_heading' => 'MALE']] : []), ...array_map($map, $males),
            ...($females ? [['_heading' => 'FEMALE']] : []), ...array_map($map, $females),
        ];
    }

    /** Flat student rows keep the packet's boys-first order unless the viewer chose A–Z. */
    private static function flatRows(array $rows): array
    {
        if (StudentOrder::bySex(StudentOrder::SEX)) {
            return $rows;
        }
        usort($rows, fn ($a, $b) => strcmp(StudentOrder::nameKey($a['name']), StudentOrder::nameKey($b['name'])));

        return $rows;
    }

    // ── per document ────────────────────────────────────────────────────────

    private static function classProfile(array $doc): array
    {
        $rows = array_map(fn ($r) => $r['kind'] === 'heading'
            ? ['_heading' => $r['label']]
            : ['label' => str_repeat("\u{00A0}", $r['level'] * 3).$r['label'], 'male' => $r['male'], 'female' => $r['female'], 'total' => $r['total'], 'pct' => $r['pct']],
            $doc['rows']);
        $notes = array_values(array_filter(array_map(fn ($r) => $r['kind'] === 'row' ? ($r['note'] ?? null) : null, $doc['rows'])));

        return [self::table(
            [self::col('label', 'Area'), self::col('male', 'Male', 'int'), self::col('female', 'Female', 'int'), self::col('total', 'Total', 'int'), self::col('pct', '%', 'pct')],
            $rows, null,
            array_merge(["No. of students in class: {$doc['total']} ({$doc['male_total']} male, {$doc['female_total']} female)"], $notes),
        )];
    }

    private static function attendanceGraph(array $doc): array
    {
        $cols = [self::col('month', 'Month'), ...array_map(fn ($s) => self::col($s, $s, 'int'), array_keys($doc['series']))];
        $rows = [];
        foreach ($doc['months'] as $i => $month) {
            $row = ['month' => $month];
            foreach ($doc['series'] as $name => $values) {
                $row[$name] = $values[$i] ?? 0;
            }
            $rows[] = $row;
        }

        return [self::table($cols, $rows, null, [
            'Perfect Attendance = number of students with perfect attendance',
            'Tardies / Cutting Class / Absences = number of students with at least one such incident that month',
        ])];
    }

    private static function attendanceInfraction(array $doc): array
    {
        $tables = [self::table(
            [self::col('label', 'Infraction'), self::col('students', 'No. of students', 'int'), self::col('pct', 'Percentage', 'pct')],
            array_map(fn ($s) => ['label' => $s['label'], 'students' => $s['students'], 'pct' => $s['pct']], $doc['summary']),
            'Attendance infractions',
        )];
        foreach (['tardies' => 'Unexcused tardies', 'absences' => 'Unexcused absences', 'cutting' => 'Unexcused cutting class'] as $k => $title) {
            $tables[] = self::table(
                [self::col('reason', 'Reason'), self::col('count', 'No. of responses / frequency', 'int'), self::col('pct', 'Percentage', 'pct')],
                array_map(fn ($r) => ['reason' => $r['reason'], 'count' => $r['count'], 'pct' => $r['pct']], $doc['reasons'][$k]['rows']),
                "Underlying reasons — {$title}", ["Total responses: {$doc['reasons'][$k]['total']}"],
            );
        }

        return $tables;
    }

    private static function attendanceSummary(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['months'] as $m) {
            $cols[] = self::col("m_{$m['key']}", $m['label'], 'text', 'center');
        }
        array_push($cols, self::col('T', 'T', 'int'), self::col('CC', 'CC', 'int'), self::col('A', 'A', 'int'), self::col('perfect', 'Perfect', 'text', 'center'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'T' => $r['totals']['T'], 'CC' => $r['totals']['CC'], 'A' => $r['totals']['A'], 'perfect' => $r['perfect']];
            foreach ($doc['months'] as $m) {
                $c = $r['months'][$m['key']];
                $row["m_{$m['key']}"] = $c['perfect'] ? '✓' : trim(implode(' ', array_filter([$c['T'] ? "T{$c['T']}" : '', $c['CC'] ? "CC{$c['CC']}" : '', $c['A'] ? "A{$c['A']}" : ''])));
            }

            return $row;
        };

        $sumCols = [self::col('code', 'Code', 'text')];
        foreach (['M' => 'Male', 'F' => 'Female'] as $sex => $label) {
            foreach ($doc['months'] as $m) {
                $sumCols[] = self::col("{$sex}_{$m['key']}", "{$label} {$m['label']}", 'int');
            }
            $sumCols[] = self::col("{$sex}_Q", "{$label} Quarter", 'int');
        }
        $sumRows = [];
        foreach (['T', 'ET', 'UT', 'CC', 'ECC', 'UCC', 'A', 'EA', 'UA', 'perfect'] as $code) {
            $row = ['code' => $code === 'perfect' ? 'Perfect attendance' : $code];
            foreach (['M', 'F'] as $sex) {
                foreach ($doc['months'] as $m) {
                    $row["{$sex}_{$m['key']}"] = $doc['summary'][$sex][$code][$m['key']];
                }
                $row["{$sex}_Q"] = $doc['summary'][$sex][$code]['Q'];
            }
            $sumRows[] = $row;
        }

        return [
            self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), 'Summary of attendance and punctuality',
                ['T = tardy, CC = cutting class, A = absence. A check mark means no incident that month.']),
            self::table($sumCols, $sumRows, 'Number of students with T / CC / A',
                ['E = excused, U = unexcused (ET, UT, ECC, UCC, EA, UA). Counts are students, not incidents.']),
        ];
    }

    private static function unexcusedSummary(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['months'] as $m) {
            $cols[] = self::col("m_{$m['key']}", $m['label'], 'pts');
        }
        array_push($cols, self::col('total', 'Total', 'pts'), self::col('remark', 'Remarks'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'total' => $r['total'], 'remark' => $r['remark']];
            foreach ($doc['months'] as $m) {
                $row["m_{$m['key']}"] = $r['months'][$m['key']];
            }

            return $row;
        };

        return [self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), null,
            array_map(fn ($l) => "{$l['range']}: {$l['remark']}", $doc['legend']))];
    }

    private static function gradingSheet(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        $units = ['name' => 'Units'];
        foreach ($doc['columns'] as $i => $label) {
            $cols[] = self::col("s{$i}", $label, 'g2');
            if (isset($doc['units'][$label])) {
                $units["s{$i}"] = rtrim(rtrim(number_format((float) $doc['units'][$label], 2, '.', ''), '0'), '.');
            }
        }
        array_push($cols, self::col('smct', 'SMCT average', 'g2'), self::col('gwa', 'GWA', 'g2'), self::col('trunc', 'TRUNC', 'g2'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'smct' => $r['smct'], 'gwa' => $r['gwa'], 'trunc' => $r['trunc']];
            foreach ($doc['columns'] as $i => $label) {
                $cell = $r['cells'][$label];
                $row["s{$i}"] = $cell['compliance'] ? 'Comp' : $cell['grade'];
                if ($tag = self::subjectTag($cell['subject'] ?? null, $doc['subject_codes'] ?? [])) {
                    $row['_tags']["s{$i}"] = $tag;
                }
            }

            return $row;
        };

        $table = self::table($cols, self::sexRows($doc['males'], $doc['females'], $map, StudentOrder::ALPHA), null,
            ['SMCT subjects: '.implode(', ', $doc['smct_labels']).'. Blank = grade not yet available (INC). Comp = compliance-graded subject, excluded from SMCT and GWA.']);
        $table['subheader'] = count($units) > 1 ? $units : null;
        [$table['rows'], $table['legend']] = self::colourTags($table['rows']);

        return [$table];
    }

    /** Elective badge tints (bg, fg) — keeps clear of the Biology/Chemistry/Physics hues. */
    private const ELECTIVE_TONES = [
        ['#ccfbf1', '#115e59'], ['#ffe4e6', '#9f1239'], ['#ffedd5', '#9a3412'], ['#cffafe', '#155e75'],
        ['#fce7f3', '#9d174d'], ['#ecfccb', '#3f6212'], ['#e7e5e4', '#44403c'], ['#fef9c3', '#713f12'],
    ];

    private const SCIENCE_TONES = ['BIO' => ['#dcfce7', '#166534'], 'CHEM' => ['#fef3c7', '#92400e'], 'PHYS' => ['#dbeafe', '#1e40af']];

    /**
     * Short badge for the Science Core / Elective cell: which subject the student actually took. Recognised from the
     * subject name (not the column label, which an admin can rename). Colours are added later by colourTags().
     *
     * @param  array<string,string>  $codes  subject name => Subjects.code
     * @return array{code:string,name:string,group:string}|null
     */
    private static function subjectTag(?string $subject, array $codes = []): ?array
    {
        $subject = trim((string) $subject);
        if ($subject === '') {
            return null;
        }
        if (preg_match('/^(Biology|Chemistry|Physics)\s+(\d+)\s+Level\s+2/i', $subject, $m)) {
            $short = ScmSubjectSync::ABBREVIATIONS[mb_strtoupper($m[1])];

            return ['code' => "{$short} {$m[2]}", 'name' => "{$m[1]} {$m[2]}", 'group' => 'Science Core'];
        }
        if (stripos($subject, 'Elective:') === 0) {
            $name = trim(substr($subject, 9));
            $stored = $codes[$subject] ?? null;
            $code = $stored ? preg_replace(['/^EL-/i', '/-G\d+$/i'], '', $stored) : self::initials($name);

            return ['code' => mb_strtoupper($code), 'name' => $name, 'group' => 'Elective'];
        }

        return null;
    }

    /** "Design and Make Technology" → DMT, "Computer Science 5" → CS5 (fallback when the Subjects table has no code). */
    private static function initials(string $name): string
    {
        $name = trim(preg_replace('/\(.*?\)/', '', $name));
        $words = array_values(array_filter(preg_split('/[\s:]+/', $name)));
        if (count($words) === 1) {
            return mb_substr($words[0], 0, 4);
        }
        $out = '';
        foreach ($words as $w) {
            if (in_array(mb_strtolower($w), ['and', 'of', 'the', 'in', 'for'], true)) {
                continue;
            }
            $out .= ctype_digit($w) ? $w : mb_strtoupper(mb_substr($w, 0, 1));
        }

        return $out;
    }

    /**
     * Give every tag its tint and build the legend. Electives take the palette in code order, so each elective on
     * the sheet gets its own colour (up to 8) — the legend is what makes the colours readable.
     *
     * @return array{0:array,1:list<array{group:string,items:list<array{code:string,name:string,bg:string,fg:string}>}>}
     */
    private static function colourTags(array $rows): array
    {
        $found = [];
        foreach ($rows as $r) {
            foreach ($r['_tags'] ?? [] as $t) {
                $found[$t['group']][$t['code']] = $t['name'];
            }
        }
        $tones = [];
        foreach (['Science Core', 'Elective'] as $group) {
            $codes = array_keys($found[$group] ?? []);
            sort($codes);
            foreach ($codes as $i => $code) {
                $tones[$group][$code] = $group === 'Science Core'
                    ? self::SCIENCE_TONES[strtok($code, ' ')]
                    : self::ELECTIVE_TONES[$i % count(self::ELECTIVE_TONES)];
            }
        }
        foreach ($rows as &$r) {
            foreach ($r['_tags'] ?? [] as $k => $t) {
                [$bg, $fg] = $tones[$t['group']][$t['code']];
                $r['_tags'][$k] = ['code' => $t['code'], 'bg' => $bg, 'fg' => $fg];
            }
        }
        unset($r);

        $legend = [];
        foreach ($tones as $group => $byCode) {
            $legend[] = ['group' => $group, 'items' => array_map(
                fn ($code) => ['code' => $code, 'name' => $found[$group][$code], 'bg' => $byCode[$code][0], 'fg' => $byCode[$code][1]],
                array_keys($byCode),
            )];
        }

        return [$rows, $legend];
    }

    private static function directorsList(array $doc): array
    {
        $map = fn (array $r) => ['no' => $r['no'], 'name' => $r['name'], 'scholar' => $r['scholar'], 'average' => $r['average']];

        return [self::table(
            [self::col('no', '#', 'int', 'center'), self::col('name', 'Name of students'), self::col('scholar', 'Regional / City'), self::col('average', 'Average', 'g2')],
            self::sexRows($doc['males'], $doc['females'], $map), null, [$doc['footer']],
        )];
    }

    private static function lowGradeSummary(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('subject', 'Subject'), self::col('units', 'Units', 'g2'),
                self::col('grade', 'Grade', 'g2'), self::col('smct', 'SMCT ave', 'g2'), self::col('gwa', 'GWA', 'g2'), self::col('total_units', 'Total units', 'g2')],
            self::flatRows($doc['rows']), null, [$doc['none'] ? 'None' : $doc['footer']],
        )];
    }

    private static function smctGwaSummary(array $doc): array
    {
        $rows = array_map(fn ($r) => [
            'name' => $r['name'], 'sex' => $r['sex'],
            'subjects' => implode('; ', array_map(fn ($s) => "{$s['subject']} ({$s['units']}u) ".self::gradeText($s['grade']), $r['subjects'])),
            'smct' => $r['smct'], 'gwa' => $r['gwa'], 'problem' => $r['problem'],
            'actions_adviser' => $r['actions_adviser'], 'actions_teacher' => $r['actions_teacher'],
        ], self::flatRows($doc['rows']));

        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('subjects', 'Subject / units / grade'), self::col('smct', 'SMCT ave', 'g2'),
                self::col('gwa', 'GWA', 'g2'), self::col('problem', 'Problem'), self::col('actions_adviser', 'Actions by the adviser'), self::col('actions_teacher', 'Actions by the subject teacher')],
            $rows, null, [$doc['none'] ? 'None' : $doc['footer']],
        )];
    }

    private static function lowGradeReport(array $doc): array
    {
        $tables = [];
        foreach ($doc['entries'] as $e) {
            $prev = $e['previous_grade'] === null ? '' : ', previous '.self::gradeText($e['previous_grade']);
            $tables[] = self::table(
                [self::col('label', 'Grade breakdown'), self::col('score', 'Score', 'text'), self::col('weighted', 'Weighted', 'g2')],
                array_map(fn ($b) => ['label' => $b['label'], 'score' => $b['score'], 'weighted' => $b['weighted']], $e['breakdown']),
                "{$e['name']} — {$e['subject']} (present ".self::gradeText($e['present_grade'])."{$prev})",
            );
        }

        return $tables;
    }

    private static function anecdotalReport(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('smct', 'SMCT ave', 'g2'), self::col('gwa', 'GWA', 'g2'), self::col('narrative', 'Narrative'), self::col('status', 'Status')],
            array_map(fn ($r) => ['name' => $r['name'], 'smct' => $r['smct'], 'gwa' => $r['gwa'], 'narrative' => $r['narrative'], 'status' => $r['status']], self::flatRows($doc['rows'])),
            null, $doc['none'] ? ['NONE'] : [],
        )];
    }

    private static function academicBehaviorSummary(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('nature', 'Nature of offense'), self::col('frequency', 'Frequency', 'int'),
                self::col('actions', 'Action(s) taken'), self::col('status', 'Status')],
            $doc['rows'], null, [$doc['footer'], $doc['note']],
        )];
    }

    private static function characterRating(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['traits'] as $t) {
            for ($i = 1; $i <= 7; $i++) {
                $cols[] = self::col("{$t['code']}{$i}", "{$t['code']}{$i}", 'text', 'center');
            }
        }
        // one mode column per trait (A–G) after all the rater columns
        foreach ($doc['traits'] as $t) {
            $cols[] = self::col("{$t['code']}_mode", "{$t['code']} mode", 'text', 'center');
        }

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name']];
            foreach ($doc['traits'] as $t) {
                foreach ($r['traits'][$t['code']]['ratings'] as $i => $rating) {
                    $adjusted = ! empty($r['traits'][$t['code']]['cells'][$i]['override']);
                    $row[$t['code'].($i + 1)] = $rating.($adjusted && $rating !== null ? '*' : '');
                }
                $mode = $r['traits'][$t['code']]['mode'];
                $row["{$t['code']}_mode"] = $mode.(! empty($r['traits'][$t['code']]['override']) && $mode !== null ? '*' : '');
            }

            return $row;
        };

        $notes = array_map(fn ($t) => "{$t['code']} — {$t['name']}", $doc['traits']);
        $min = (int) ($doc['min_raters'] ?? 5);
        foreach (array_merge($doc['males'], $doc['females']) as $r) {
            foreach ($r['cell_adjustments'] ?? [] as $a) {
                $was = $a['teacher'] === null ? 'no rating from the teacher' : "the teacher rated {$a['teacher']}";
                $notes[] = "* {$r['name']}, trait {$a['trait']} — {$a['by']}: {$was}; set by the adviser to {$a['rating']}: {$a['reason']}";
            }
        }
        foreach (array_merge($doc['males'], $doc['females']) as $r) {
            foreach ($r['trait_adjustments'] ?? [] as $a) {
                $was = $a['computed'] === null ? 'no computed mode' : "computed mode {$a['computed']}";
                $notes[] = "* {$r['name']}, trait {$a['trait']} mode — {$was}; set by the adviser to {$a['rating']}: {$a['reason']}";
            }
        }
        $notes[] = "Each trait's mode is the single most frequent rating across all of its subject teachers, at least {$min} (CIM 4.6 §3.4.2.2). Only the first 7 raters are printed; every rater counts toward the mode.";

        return [self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), null, $notes, true)];
    }
}
