<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class AttendanceDocuments
{
    private const CODES = [
        'T' => ['ET', 'UT'], 'ET' => ['ET'], 'UT' => ['UT'],
        'CC' => ['ECC', 'UCC'], 'ECC' => ['ECC'], 'UCC' => ['UCC'],
        'A' => ['EA', 'UA'], 'EA' => ['EA'], 'UA' => ['UA'],
    ];

    public function __construct(private ScmComputeService $c)
    {
    }

    /** @return array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int} */
    public static function totals(array $student): array
    {
        $t = ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0];
        foreach ($student['months'] as $month) {
            foreach ($t as $k => $_) {
                $t[$k] += (int) ($month[$k] ?? 0);
            }
        }

        return $t;
    }

    private static function sum(array $month, array $keys): int
    {
        return array_sum(array_map(fn ($k) => (int) ($month[$k] ?? 0), $keys));
    }

    public function classProfile(array $data, ScmRules $rules): array
    {
        $students = $data['students'];
        $total = count($students);
        $count = function (callable $pred) use ($students, $total): array {
            $m = $f = 0;
            foreach ($students as $s) {
                if ($pred($s)) {
                    $s['sex'] === 'M' ? $m++ : $f++;
                }
            }

            return ['male' => $m, 'female' => $f, 'total' => $m + $f, 'pct' => $this->c->percent($m + $f, $total)];
        };

        $dl = fn ($s) => $this->c->qualifiesDirectorsList($s['gwa'], $s['unexcused_points'], $rules);
        $std = fn ($s) => $this->c->meetsStandard($s['gwa'], $s['unexcused_points'], $rules);
        $below = fn ($s) => $this->c->isBelowStandard($s['gwa'], $rules);
        $low = fn ($s) => collect($s['grades'])->contains(fn ($g) => $this->c->isLowGrade($g['grade'], $rules));
        $any = fn (string $k) => fn ($s) => self::totals($s)[$k] > 0;
        $standard = number_format($rules->get('standard_gwa'), 2);

        $row = fn (string $key, string $label, int $level, array $counts, ?string $note = null) => ['kind' => 'row', 'key' => $key, 'label' => $label, 'level' => $level, 'note' => $note] + $counts;
        $heading = fn (string $label) => ['kind' => 'heading', 'label' => $label];

        $rows = [
            $heading('ACADEMIC'),
            $row('dl', "STUDENTS IN THE DIRECTOR'S LIST", 0, $count($dl)),
            $row('dl_city', 'City Scholar (Extern)', 1, $count(fn ($s) => $dl($s) && $s['scholar'] === 'City'), '*Externs = Non-Dormers'),
            $row('dl_regional', 'Regional Scholar (Intern)', 1, $count(fn ($s) => $dl($s) && $s['scholar'] === 'Regional'), '*Interns = Dormers'),
            $row('standard', 'STUDENTS MEETING THE STANDARD', 0, $count($std),
                "*No. of students with GWA {$standard} or better, with at most ".(int) $rules->get('max_unexcused').' unexcused absences'),
            $row('below', "STUDENTS WITH GWA LOWER THAN {$standard}", 0, $count($below)),
            $row('below_city', 'City Scholar (Extern)', 1, $count(fn ($s) => $below($s) && $s['scholar'] === 'City')),
            $row('below_regional', 'Regional Scholar (Intern)', 1, $count(fn ($s) => $below($s) && $s['scholar'] === 'Regional')),
            $row('low_grades', 'NO. OF STUDENTS WITH LOW GRADES ('.number_format($rules->get('low_grade_threshold'), 2).' or below)', 0, $count($low)),
            $heading('ATTENDANCE'),
            $row('perfect', 'STUDENTS WITH PERFECT ATTENDANCE', 0, $count(fn ($s) => $s['perfect'])),
            $heading('TARDIES'),
            $row('tardy_excused', 'Excused', 1, $count($any('ET'))),
            $row('tardy_unexcused', 'Unexcused', 1, $count($any('UT'))),
            $heading('CUTTING CLASS'),
            $row('cutting_excused', 'Excused', 1, $count($any('ECC'))),
            $row('cutting_unexcused', 'Unexcused', 1, $count($any('UCC'))),
            $heading('ABSENCES'),
            $row('absent_excused', 'Excused', 1, $count($any('EA'))),
            $row('absent_unexcused', 'Unexcused', 1, $count($any('UA'))),
            $row('exceeded', 'STUDENTS WHO HAVE EXCEEDED THE ALLOWABLE NO. OF ABSENCES', 0, $count(fn ($s) => $s['standing'] === 'Termination'),
                '*Students with '.(int) $rules->get('termination_at').' or more unexcused absences throughout the school year'),
        ];

        $male = count(array_filter($students, fn ($s) => $s['sex'] === 'M'));

        return ['total' => $total, 'male_total' => $male, 'female_total' => $total - $male, 'rows' => $rows];
    }

    public function attendanceGraph(array $data): array
    {
        $series = ['Perfect Attendance' => [], 'Tardies' => [], 'Cutting Class' => [], 'Absences' => []];
        foreach ($data['meta']['months'] as $m) {
            $perfect = $tardy = $cut = $abs = 0;
            foreach ($data['students'] as $s) {
                $month = $s['months'][$m['key']] ?? [];
                $t = self::sum($month, ['ET', 'UT']);
                $c = self::sum($month, ['ECC', 'UCC']);
                $a = self::sum($month, ['EA', 'UA']);
                $perfect += ($t + $c + $a) === 0 ? 1 : 0;
                $tardy += $t > 0 ? 1 : 0;
                $cut += $c > 0 ? 1 : 0;
                $abs += $a > 0 ? 1 : 0;
            }
            $series['Perfect Attendance'][] = $perfect;
            $series['Tardies'][] = $tardy;
            $series['Cutting Class'][] = $cut;
            $series['Absences'][] = $abs;
        }

        return ['months' => array_column($data['meta']['months'], 'label'), 'series' => $series];
    }

    public function attendanceInfraction(array $data): array
    {
        $total = count($data['students']);
        $students = fn (string $k) => count(array_filter($data['students'], fn ($s) => self::totals($s)[$k] > 0));
        $summary = [
            ['label' => 'Unexcused Tardies', 'students' => $students('UT')],
            ['label' => 'Unexcused Absences', 'students' => $students('UA')],
            ['label' => 'Unexcused Cutting Class', 'students' => $students('UCC')],
        ];
        $summary = array_map(fn ($r) => $r + ['pct' => $this->c->percent($r['students'], $total)], $summary);

        $reasons = [];
        foreach (['tardies', 'absences', 'cutting'] as $kind) {
            $map = $data['reasons'][$kind] ?? [];
            arsort($map);
            $sum = array_sum($map);
            $rows = [];
            foreach ($map as $reason => $count) {
                $rows[] = ['reason' => (string) $reason, 'count' => $count, 'pct' => $this->c->percent($count, $sum)];
            }
            $reasons[$kind] = ['rows' => $rows, 'total' => $sum];
        }

        return ['summary' => $summary, 'reasons' => $reasons];
    }

    public function attendanceSummary(array $data): array
    {
        $months = $data['meta']['months'];
        $blank = fn () => array_fill_keys(array_column($months, 'key'), 0) + ['Q' => 0];
        $summary = ['M' => [], 'F' => []];
        foreach (['M', 'F'] as $sex) {
            foreach ([...array_keys(self::CODES), 'perfect'] as $code) {
                $summary[$sex][$code] = $blank();
            }
        }

        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $sex = $s['sex'];
            $monthRows = [];
            $quarterAny = array_fill_keys(array_keys(self::CODES), false);
            foreach ($months as $m) {
                $mm = $s['months'][$m['key']] ?? [];
                $t = self::sum($mm, self::CODES['T']);
                $cc = self::sum($mm, self::CODES['CC']);
                $a = self::sum($mm, self::CODES['A']);
                $perfectMonth = ($t + $cc + $a) === 0;
                $monthRows[$m['key']] = ['T' => $t, 'CC' => $cc, 'A' => $a, 'perfect' => $perfectMonth];
                foreach (self::CODES as $code => $keys) {
                    if (self::sum($mm, $keys) > 0) {
                        $summary[$sex][$code][$m['key']]++;
                        $quarterAny[$code] = true;
                    }
                }
                $perfectMonth && $summary[$sex]['perfect'][$m['key']]++;
            }
            foreach ($quarterAny as $code => $any) {
                $any && $summary[$sex][$code]['Q']++;
            }
            $s['perfect'] && $summary[$sex]['perfect']['Q']++;

            $totals = self::totals($s);
            $rows[$sex][] = [
                'no' => count($rows[$sex]) + 1, 'name' => $s['name'], 'months' => $monthRows,
                'totals' => ['T' => $totals['ET'] + $totals['UT'], 'CC' => $totals['ECC'] + $totals['UCC'], 'A' => $totals['EA'] + $totals['UA']],
                'perfect' => $s['perfect'],
            ];
        }

        return ['months' => $months, 'males' => $rows['M'], 'females' => $rows['F'], 'summary' => $summary];
    }

    public function unexcusedSummary(array $data, ScmRules $rules): array
    {
        $ytdMonths = $data['meta']['ytd_months'] ?? $data['meta']['months'];
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $byMonth = [];
            foreach ($ytdMonths as $m) {
                $points = (float) ($s['ytd_months'][$m['key']] ?? 0);
                $byMonth[$m['key']] = $points > 0 ? $points : null;
            }
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'], 'months' => $byMonth,
                'total' => round((float) $s['unexcused_points'], 2), 'remark' => $s['standing'],
            ];
        }

        $label = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $probation = $rules->get('probation_at');
        $termination = $rules->get('termination_at');

        return [
            'months' => $ytdMonths, 'males' => $rows['M'], 'females' => $rows['F'],
            'legend' => [
                ['range' => '0 – '.$label($probation - 0.01), 'remark' => 'Good Standing'],
                ['range' => $label($probation).' – '.$label($termination - 0.01), 'remark' => 'Probationary'],
                ['range' => $label($termination).' and above', 'remark' => 'Termination'],
            ],
        ];
    }
}
