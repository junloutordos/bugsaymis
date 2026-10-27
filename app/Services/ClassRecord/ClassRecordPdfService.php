<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\StanineLookup;
use App\Support\OnePageFitter;
use Mpdf\Mpdf;
use Mpdf\MpdfException;

class ClassRecordPdfService
{
    private const QUARTER_LABELS = ['', 'First', 'Second', 'Third', 'Fourth'];

    public function __construct(
        private readonly GradeComputationService $grader,
        private readonly ClassRecordFooterBuilder $footer,
    ) {}

    /**
     * Generate a PDF for one quarter. Returns raw PDF bytes.
     */
    public function exportQuarter(ClassRecord $classRecord, int $quarter): string
    {
        $classRecord->loadMissing(['teacher:id,name,position', 'gradingOption.categories']);

        $qModel = ClassRecordQuarter::where('class_record_id', $classRecord->id)
            ->where('quarter', $quarter)
            ->with(['assessments.gradingCategory', 'students.scores'])
            ->first();

        if (! $qModel) {
            throw new \RuntimeException("Quarter {$quarter} not found.");
        }

        $optionId = $qModel->grading_option_id ?? $classRecord->grading_option_id;
        $option = $optionId ? GradingOption::find($optionId) : null;

        $html = $option?->isComplianceMode()
            ? $this->buildComplianceHtml($classRecord, $qModel, $this->buildCategories($classRecord, $qModel), $option)
            : $this->buildNumericQuarterHtml($classRecord, $qModel);

        // Same letterhead as the WAT/ILA PDFs: full-bleed repeating header/footer
        // images, with margins sized from the images' own aspect ratio (A3 = 420mm wide).
        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 420) + 3 : 39;
        $footerMm = $fInfo ? round(($fInfo[1] / $fInfo[0]) * 420) + 3 : 39;

        // The repeating JPEGs are embedded on every page of a multi-page record.
        \App\Support\MemoryLimit::atLeast('256M');

        // One page, always: the layout is shrunk (spacing first, fonts gently, floor 4.8pt) until it fits.
        $makeMpdf = function () use ($headerPath, $footerPath, $headerMm, $footerMm, $quarter, $classRecord): Mpdf {
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A3',
                'orientation' => 'L',
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => $headerMm + 2,
                'margin_bottom' => $footerMm,
                'margin_header' => 0,
                'margin_footer' => 0,
                'default_font' => 'dejavusans',
                'default_font_size' => 7,
                'tempDir' => sys_get_temp_dir(),
            ]);

            $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
            $mpdf->SetHTMLFooter('<img src="'.$footerPath.'" style="width:100%; display:block;">');

            $mpdf->SetTitle(sprintf(
                'Class Record Q%d — %s — %s',
                $quarter,
                $classRecord->display_name,
                $classRecord->year_level_section,
            ));
            $mpdf->SetAuthor('Atlas');

            return $mpdf;
        };

        try {
            return OnePageFitter::render(
                $makeMpdf,
                $html,
                // last resort for absurdly large records: drop the optional grading-scale / compliance notes
                fn (string $h) => preg_replace('/<!--fit-optional-->.*?<!--\/fit-optional-->/s', '', $h),
                "class record {$classRecord->id} Q{$quarter}",
            );

        } catch (MpdfException $e) {
            throw new \RuntimeException('PDF generation failed: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Numeric-mode quarter export — the original computation + HTML build,
     * extracted unchanged so exportQuarter() can branch before doing any of
     * this work for a compliance-mode option.
     */
    private function buildNumericQuarterHtml(ClassRecord $classRecord, ClassRecordQuarter $qModel): string
    {
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
        $quarter = $qModel->quarter;

        $categories = $this->buildCategories($classRecord, $qModel);
        $studentsData = $this->buildStudentScores($qModel);
        $previousByMaster = $this->getPreviousRunningGrades($classRecord, $quarter, $stanine);
        $previousGrades = $qModel->students
            ->filter(fn ($student) => $student->student_id !== null)
            ->mapWithKeys(fn ($student) => [
                $student->id => $previousByMaster[$student->student_id] ?? null,
            ])
            ->filter(fn ($grade) => $grade !== null)
            ->all();

        $result = $this->grader->computeFullClassRecord([
            'quarter' => $quarter,
            'gradingOption' => ['categories' => $categories],
            'students' => $studentsData,
            'stanineLookup' => $stanine,
            'gradingScheme' => $classRecord->gradingScheme(),
            'previousQuarterGrades' => $previousGrades,
        ]);

        $gradeMap = [];
        foreach ($result['students'] as $row) {
            $gradeMap[$row['studentId']] = $row;
        }

        $scoreLookup = [];
        foreach ($qModel->students as $student) {
            $scoreLookup[$student->id] = $student->scores
                ->mapWithKeys(fn ($s) => [$s->class_record_assessment_id => $s->score])
                ->toArray();
        }

        return $this->buildHtml($classRecord, $qModel, $categories, $gradeMap, $scoreLookup, $stanine);
    }

    // ── Data builders ─────────────────────────────────────────────────────────

    private function buildCategories(ClassRecord $classRecord, ClassRecordQuarter $quarter): array
    {
        $optionId = $quarter->grading_option_id ?? $classRecord->grading_option_id;
        $option = $optionId ? GradingOption::with('categories')->find($optionId) : null;
        $leaves = $option ? $option->leafCategories()->sortBy('sort_order')->values() : collect();

        return $leaves->map(function ($cat) use ($quarter) {
            return [
                'id' => $cat->id,
                'code' => $cat->code,
                'name' => (string) $cat->name,
                'weight' => (float) $cat->weight,
                'assessments' => $quarter->assessments
                    ->where('grading_category_id', $cat->id)
                    ->where('is_graded', true)
                    ->sortBy(fn ($assessment) => $assessment->chronologicalSortKey())
                    ->values()
                    ->map(fn ($a, $i) => [
                        'id' => $a->id,
                        'maxScore' => (float) $a->max_score,
                        'num' => $a->displayNumber($cat->code, $i),
                    ])
                    ->values()
                    ->toArray(),
            ];
        })->toArray();
    }

    private function buildStudentScores(ClassRecordQuarter $quarter): array
    {
        return $quarter->students->map(function ($student) {
            return [
                'id' => $student->id,
                'scores' => $student->scores
                    ->mapWithKeys(fn ($s) => [
                        $s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null,
                    ])->toArray(),
            ];
        })->toArray();
    }

    /**
     * Recursively compute running grades from the previous quarter (depth ≤ 3).
     */
    private function getPreviousRunningGrades(ClassRecord $classRecord, int $quarter, array $stanine): array
    {
        if ($quarter <= 1) {
            return [];
        }

        $prevModel = ClassRecordQuarter::where('class_record_id', $classRecord->id)
            ->where('quarter', $quarter - 1)
            ->with(['assessments.gradingCategory', 'students.scores'])
            ->first();

        if (! $prevModel) {
            return [];
        }

        $classRecord->loadMissing('gradingOption.categories');
        $categories = $this->buildCategories($classRecord, $prevModel);
        $studentsData = $this->buildStudentScores($prevModel);
        $prevPrevByMaster = $this->getPreviousRunningGrades($classRecord, $quarter - 1, $stanine);
        $prevPrev = $prevModel->students
            ->filter(fn ($student) => $student->student_id !== null)
            ->mapWithKeys(fn ($student) => [
                $student->id => $prevPrevByMaster[$student->student_id] ?? null,
            ])
            ->filter(fn ($grade) => $grade !== null)
            ->all();

        $result = $this->grader->computeFullClassRecord([
            'quarter' => $quarter - 1,
            'gradingOption' => ['categories' => $categories],
            'students' => $studentsData,
            'stanineLookup' => $stanine,
            'gradingScheme' => $classRecord->gradingScheme(),
            'previousQuarterGrades' => $prevPrev,
        ]);

        $grades = [];
        $studentMap = $prevModel->students->keyBy('id');
        foreach ($result['students'] as $row) {
            $masterStudentId = $studentMap->get((int) $row['studentId'])?->student_id;
            if ($masterStudentId) {
                $grades[$masterStudentId] = $row['runningGrade'] ?? null;
            }
        }

        return $grades;
    }

    // ── HTML builder ──────────────────────────────────────────────────────────

    private function buildHtml(
        ClassRecord $classRecord,
        ClassRecordQuarter $quarter,
        array $categories,
        array $gradeMap,
        array $scoreLookup,
        array $stanine,
    ): string {

        // CIM 4.6 Rev 2 (SY 2026-2027+) cumulative layout vs. the legacy QGE / R.GE layout.
        $v2 = $classRecord->gradingScheme() === GradeComputationService::SCHEME_V2;
        $cumulative = $v2 && $quarter->quarter > 1;
        $summaryCols = ! $v2 ? 4 : ($cumulative ? 8 : 3);

        // Column widths are computed rather than left to mPDF's auto layout, which hands any
        // spare table width to the text column (Adjectival Equivalent) on records with few assessments.
        $adjChars = collect($gradeMap)
            ->map(fn ($g) => mb_strlen((string) ($g['runningAdjectival'] ?? $g['adjectivalEquivalent'] ?? '')))
            ->max() ?? 0;
        $adjMm = max(16, ceil($adjChars * 1.6) + 4);
        $otherMm = 7 + 40 + 8 + array_sum(array_map(fn ($c) => count($c['assessments']) * 7 + 24, $categories))
            + (! $v2 ? 18 : ($cumulative ? 60 : 9));
        $availableMm = 404; // A3 landscape less the 8mm side padding
        $scale = $otherMm + $adjMm < $availableMm ? min(1.5, ($availableMm - $adjMm) / $otherMm) : 1;
        $mm = fn (float $v) => round($v * $scale, 1).'mm';
        $fits = $otherMm + $adjMm < $availableMm;
        $tableWidth = $fits ? $availableMm.'mm' : '100%';
        // whatever the capped scale leaves over goes to the Student Name column, never to the ratings
        $nameMm = round(40 * $scale + ($fits ? $availableMm - $adjMm - $otherMm * $scale : 0), 1).'mm';

        $th = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#e4eaf6; font-weight:bold;';
        $thG = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#cdd8f0; font-weight:bold;';
        $thP = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#d4ddf5; font-weight:bold;';
        $td = 'border:0.4pt solid #c8d4de; padding:1px 2px; text-align:center;';
        $tdN = 'border:0.4pt solid #c8d4de; padding:1px 4px; text-align:left;';
        $tdP = 'border:0.4pt solid #c8d4de; padding:1px 2px; text-align:center; background:#edf0fb; font-weight:bold;';

        $out = '<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
             .'<body style="font-family:Arial,sans-serif; font-size:7pt;"><div style="padding:0 8mm;">';

        // ── Title block ───────────────────────────────────────────────────────
        $out .= $this->titleBlock($classRecord, $quarter->quarter);

        // ── Grade table ───────────────────────────────────────────────────────
        $out .= '<table style="width:'.$tableWidth.'; border-collapse:collapse; font-size:6.5pt;">';
        $out .= '<thead>';

        // Header Row 1 — category group headers
        $out .= '<tr>';
        $out .= '<th rowspan="3" style="'.$th.' width:'.$mm(7).';">#</th>';
        $out .= '<th rowspan="3" style="'.$th.' text-align:left; width:'.$nameMm.';">Student Name</th>';

        foreach ($categories as $cat) {
            $colspan = count($cat['assessments']) + 3; // assessments + T, %, W%
            $wpct = round($cat['weight'] * 100).'%';
            $out .= '<th colspan="'.$colspan.'" style="'.$thG.'">';
            $out .= htmlspecialchars($cat['name'] !== '' ? $cat['name'] : $cat['code']).' ('.$wpct.')';
            $out .= '</th>';
        }

        $out .= '<th rowspan="3" style="'.$th.' width:'.$mm(8).';">TW%</th>';
        if (! $v2) {
            $out .= '<th rowspan="3" style="'.$th.' width:'.$mm(9).';">QGE</th>';
            $out .= '<th rowspan="3" style="'.$th.' width:'.$mm(9).';">R.GE</th>';
            $out .= '<th rowspan="3" style="'.$th.' width:'.$adjMm.'mm;">Rating</th>';
        } elseif ($cumulative) {
            $out .= '<th colspan="2" style="'.$thG.'">Q'.$quarter->quarter.'</th>';
            $out .= '<th colspan="2" style="'.$thG.'">Q'.($quarter->quarter - 1).'</th>';
            $out .= '<th colspan="3" style="'.$thG.'">Final Grade</th>';
        } else {
            $out .= '<th rowspan="3" style="'.$th.' width:'.$mm(9).';">GE</th>';
            $out .= '<th rowspan="3" style="'.$th.' width:'.$adjMm.'mm;">Adjectival Equivalent</th>';
        }
        $out .= '</tr>';

        // Header Row 2 — assessment codes
        $out .= '<tr>';
        foreach ($categories as $cat) {
            foreach ($cat['assessments'] as $a) {
                $out .= '<th style="'.$th.' width:'.$mm(7).';">'.htmlspecialchars($cat['code']).$a['num'].'</th>';
            }
            $out .= '<th style="'.$thP.' width:'.$mm(8).';">T</th>';
            $out .= '<th style="'.$thP.' width:'.$mm(8).';">%</th>';
            $out .= '<th style="'.$thP.' width:'.$mm(8).';">W%</th>';
        }
        if ($cumulative) {
            foreach ([['GE', 9], ['× 2/3', 11], ['GE', 9], ['× 1/3', 11], ['Sum', 11], ['GE', 9], ['Adjectival Eq.', null]] as [$label, $w]) {
                $out .= '<th rowspan="2" style="'.$th.' width:'.($w === null ? $adjMm.'mm' : $mm($w)).';">'.$label.'</th>';
            }
        }
        $out .= '</tr>';

        // Header Row 3 — max scores
        $out .= '<tr>';
        foreach ($categories as $cat) {
            foreach ($cat['assessments'] as $a) {
                $ms = $a['maxScore'];
                $msStr = ($ms == floor($ms)) ? (int) $ms : $ms;
                $out .= '<th style="'.$th.' font-size:5.5pt; color:#555;">/'.$msStr.'</th>';
            }
            $maxTotal = array_sum(array_column($cat['assessments'], 'maxScore'));
            $out .= '<th style="'.$thP.' font-size:5.5pt; color:#555;">/'.(($maxTotal == floor($maxTotal)) ? (int) $maxTotal : $maxTotal).'</th>';
            // Totals under % and W%: the full score and the category weight
            $out .= '<th style="'.$thP.' font-size:5.5pt; color:#555;">100%</th>';
            $out .= '<th style="'.$thP.' font-size:5.5pt; color:#555;">'.round($cat['weight'] * 100).'%</th>';
        }
        $out .= '</tr>';
        $out .= '</thead>';

        // ── Student rows ──────────────────────────────────────────────────────
        $out .= '<tbody>';
        $students = $quarter->students; // already in the viewer's A–Z / Male-Female order (ClassRecordQuarter::students())
        $rowNum = 0;

        foreach ($students as $student) {
            $rowNum++;
            $rowBg = $rowNum % 2 === 0 ? '#f3f5fb' : '#ffffff';
            $grade = $gradeMap[$student->id] ?? null;

            $out .= '<tr style="background:'.$rowBg.';">';
            $out .= '<td style="'.$td.'">'.$rowNum.'</td>';

            $name = $student->family_name.', '.$student->given_name;
            if ($student->middle_initial) {
                $name .= ' '.$student->middle_initial.'.';
            }
            $out .= '<td style="'.$tdN.'">'.htmlspecialchars($name).'</td>';

            if ($grade) {
                $catMap = [];
                foreach ($grade['categories'] as $cr) {
                    $catMap[$cr['categoryId']] = $cr;
                }

                foreach ($categories as $cat) {
                    foreach ($cat['assessments'] as $a) {
                        $raw = $scoreLookup[$student->id][$a['id']] ?? null;
                        if ($raw === null) {
                            $val = '—';
                        } else {
                            $val = ($raw == floor($raw)) ? (int) $raw : $raw;
                        }
                        $out .= '<td style="'.$td.'">'.$val.'</td>';
                    }
                    $cr = $catMap[$cat['id']] ?? null;
                    $tot = $cr ? (($cr['total'] == floor($cr['total'])) ? (int) $cr['total'] : number_format($cr['total'], 2)) : '—';
                    $pct = $cr ? number_format($cr['percentage'] * 100, 2).'%' : '—';
                    $wpctVal = $cr ? number_format($cr['weightedPercentage'] * 100, 2).'%' : '—';
                    $out .= '<td style="'.$tdP.'">'.$tot.'</td>';
                    $out .= '<td style="'.$tdP.'">'.$pct.'</td>';
                    $out .= '<td style="'.$tdP.'">'.$wpctVal.'</td>';
                }

                $twPct = number_format($grade['totalWeightedPercentage'] * 100, 2).'%';
                $out .= '<td style="'.$td.' font-weight:bold;">'.$twPct.'</td>';
                if ($cumulative) {
                    $out .= '<td style="'.$td.'">'.number_format($grade['gradeEquivalent'], 2).'</td>';
                    $out .= '<td style="'.$td.'">'.number_format($grade['currentWeighted'], 2).'</td>';
                    $out .= '<td style="'.$td.'">'.number_format($grade['previousGrade'], 2).'</td>';
                    $out .= '<td style="'.$td.'">'.number_format($grade['previousWeighted'], 2).'</td>';
                    $out .= '<td style="'.$td.'">'.number_format($grade['average'], 3).'</td>';
                    $out .= '<td style="'.$td.' font-weight:bold;">'.number_format($grade['runningGrade'], 2).'</td>';
                } elseif ($v2) {
                    $out .= '<td style="'.$td.' font-weight:bold;">'.number_format($grade['gradeEquivalent'], 2).'</td>';
                } else {
                    $out .= '<td style="'.$td.' font-weight:bold;">'.number_format($this->grader->truncateGrade($grade['gradeEquivalent']), 2).'</td>';
                    $out .= '<td style="'.$td.' font-weight:bold;">'.number_format($grade['runningGrade'], 2).'</td>';
                }

                $adj = $grade['runningAdjectival'] ?? $grade['adjectivalEquivalent'] ?? '—';
                $adjColor = $this->adjColor($adj);
                $out .= '<td style="'.$td.' color:'.$adjColor.'; font-weight:bold;">'.htmlspecialchars($adj).'</td>';
            } else {
                $blankCols = array_sum(array_map(fn ($c) => count($c['assessments']) + 3, $categories)) + $summaryCols;
                $out .= '<td colspan="'.$blankCols.'" style="'.$td.'">—</td>';
            }

            $out .= '</tr>';
        }

        if ($rowNum === 0) {
            $totalCols = array_sum(array_map(fn ($c) => count($c['assessments']) + 3, $categories)) + 2 + $summaryCols;
            $out .= '<tr><td colspan="'.$totalCols.'" style="'.$td.' text-align:center; color:#999; padding:6px;">No students found.</td></tr>';
        }

        $out .= '</tbody></table>';

        // ── Template footer: signatories → certifications → legend ───────────
        $out .= $this->footerHtml($classRecord, $quarter);

        // ── Stanine legend ────────────────────────────────────────────────────
        $out .= '<!--fit-optional-->'.($v2 ? $this->buildV2Legend() : $this->buildStanineLegend($stanine)).'<!--/fit-optional-->';

        $out .= '</div></body></html>';

        return $out;
    }

    /**
     * Compliance-mode quarter export — a checkbox grid (✓/blank per
     * activity) ending in a Compliance % + Remark column pair instead of
     * TW%/QGE/R.GE/Rating. No stanine legend (not applicable).
     */
    private function buildComplianceHtml(
        ClassRecord $classRecord,
        ClassRecordQuarter $quarter,
        array $categories,
        GradingOption $option,
    ): string {
        $passLabel = $option->compliance_pass_label ?? 'Completed';
        $failLabel = $option->compliance_fail_label ?? 'Not Completed';
        $passThreshold = (float) ($option->compliance_pass_threshold ?? 0.75);

        $studentsData = $this->buildStudentScores($quarter);
        $result = $this->grader->computeFullComplianceClassRecord([
            'gradingOption' => ['categories' => $categories],
            'students' => $studentsData,
            'passThreshold' => $passThreshold,
            'passLabel' => $passLabel,
            'failLabel' => $failLabel,
        ]);
        $complianceMap = [];
        foreach ($result['students'] as $row) {
            $complianceMap[$row['studentId']] = $row;
        }

        $scoreLookup = [];
        foreach ($quarter->students as $student) {
            $scoreLookup[$student->id] = $student->scores
                ->mapWithKeys(fn ($s) => [$s->class_record_assessment_id => $s->score])
                ->toArray();
        }

        $th = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#e4eaf6; font-weight:bold;';
        $thG = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#cdd8f0; font-weight:bold;';
        $thP = 'border:0.4pt solid #9aabbb; padding:2px 2px; text-align:center; background:#d4ddf5; font-weight:bold;';
        $td = 'border:0.4pt solid #c8d4de; padding:1px 2px; text-align:center;';
        $tdN = 'border:0.4pt solid #c8d4de; padding:1px 4px; text-align:left;';
        $tdP = 'border:0.4pt solid #c8d4de; padding:1px 2px; text-align:center; background:#edf0fb; font-weight:bold;';

        $out = '<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
             .'<body style="font-family:Arial,sans-serif; font-size:7pt;"><div style="padding:0 8mm;">';

        $out .= $this->titleBlock($classRecord, $quarter->quarter, ' (Compliance)');

        $out .= '<table style="width:100%; border-collapse:collapse; font-size:6.5pt;">';
        $out .= '<thead>';

        $out .= '<tr>';
        $out .= '<th rowspan="2" style="'.$th.' width:7mm;">#</th>';
        $out .= '<th rowspan="2" style="'.$th.' text-align:left; width:40mm;">Student Name</th>';

        foreach ($categories as $cat) {
            $colspan = count($cat['assessments']) + 2; // assessments + %, W%
            $wpct = round($cat['weight'] * 100).'%';
            $out .= '<th colspan="'.$colspan.'" style="'.$thG.'">';
            $out .= htmlspecialchars($cat['name'] !== '' ? $cat['name'] : $cat['code']).' ('.$wpct.')';
            $out .= '</th>';
        }

        $out .= '<th rowspan="2" style="'.$th.' width:14mm;">Compliance %</th>';
        $out .= '<th rowspan="2" style="'.$th.' width:20mm;">Remark</th>';
        $out .= '</tr>';

        $out .= '<tr>';
        foreach ($categories as $cat) {
            foreach ($cat['assessments'] as $a) {
                $out .= '<th style="'.$th.' width:7mm;">'.htmlspecialchars($cat['code']).$a['num'].'</th>';
            }
            $out .= '<th style="'.$thP.' width:8mm;">%</th>';
            $out .= '<th style="'.$thP.' width:8mm;">W%</th>';
        }
        $out .= '</tr>';
        $out .= '</thead>';

        $out .= '<tbody>';
        $students = $quarter->students; // already in the viewer's A–Z / Male-Female order (ClassRecordQuarter::students())
        $rowNum = 0;

        foreach ($students as $student) {
            $rowNum++;
            $rowBg = $rowNum % 2 === 0 ? '#f3f5fb' : '#ffffff';
            $compliance = $complianceMap[$student->id] ?? null;

            $out .= '<tr style="background:'.$rowBg.';">';
            $out .= '<td style="'.$td.'">'.$rowNum.'</td>';

            $name = $student->family_name.', '.$student->given_name;
            if ($student->middle_initial) {
                $name .= ' '.$student->middle_initial.'.';
            }
            $out .= '<td style="'.$tdN.'">'.htmlspecialchars($name).'</td>';

            if ($compliance) {
                $catMap = [];
                foreach ($compliance['categories'] as $cr) {
                    $catMap[$cr['categoryId']] = $cr;
                }

                foreach ($categories as $cat) {
                    foreach ($cat['assessments'] as $a) {
                        $raw = $scoreLookup[$student->id][$a['id']] ?? null;
                        // A score equal to the assessment's max = complied (✓);
                        // anything else (0, null) = not complied (blank).
                        $val = ($raw !== null && (float) $raw >= (float) $a['maxScore']) ? '✓' : '';
                        $out .= '<td style="'.$td.'">'.$val.'</td>';
                    }
                    $cr = $catMap[$cat['id']] ?? null;
                    $pct = $cr ? number_format($cr['percentage'] * 100, 2).'%' : '—';
                    $wpctVal = $cr ? number_format($cr['weightedPercentage'] * 100, 2).'%' : '—';
                    $out .= '<td style="'.$tdP.'">'.$pct.'</td>';
                    $out .= '<td style="'.$tdP.'">'.$wpctVal.'</td>';
                }

                $out .= '<td style="'.$td.' font-weight:bold;">'.number_format($compliance['compliancePercentage'], 2).'%</td>';
                $remarkColor = $compliance['passed'] ? '#059669' : '#dc2626';
                $out .= '<td style="'.$td.' color:'.$remarkColor.'; font-weight:bold;">'.htmlspecialchars($compliance['remark']).'</td>';
            } else {
                $blankCols = array_sum(array_map(fn ($c) => count($c['assessments']) + 2, $categories)) + 2;
                $out .= '<td colspan="'.$blankCols.'" style="'.$td.'">—</td>';
            }

            $out .= '</tr>';
        }

        if ($rowNum === 0) {
            $totalCols = array_sum(array_map(fn ($c) => count($c['assessments']) + 2, $categories)) + 4;
            $out .= '<tr><td colspan="'.$totalCols.'" style="'.$td.' text-align:center; color:#999; padding:6px;">No students found.</td></tr>';
        }

        $out .= '</tbody></table>';

        $out .= '<!--fit-optional--><div style="margin-top:5px; font-size:5.5pt; line-height:1.5;">';
        $out .= '<b>Compliance Rule:</b>&nbsp;Pass threshold '.round($passThreshold * 100).'% — ';
        $out .= '<span style="color:#059669;">'.htmlspecialchars($passLabel).'</span>&nbsp;/&nbsp;';
        $out .= '<span style="color:#dc2626;">'.htmlspecialchars($failLabel).'</span>';
        $out .= '</div><!--/fit-optional-->';

        $out .= $this->footerHtml($classRecord, $quarter);

        $out .= '</div></body></html>';

        return $out;
    }

    /** "{Subject} - {Section} Class Record" with "School Year … - Quarter #" beneath. */
    private function titleBlock(ClassRecord $classRecord, int $quarter, string $suffix = ''): string
    {
        $title = htmlspecialchars($classRecord->display_name.' - '.$classRecord->year_level_section.' Class Record');
        $sub = htmlspecialchars('School Year '.($classRecord->school_year ?? '').' - Quarter '.$quarter.$suffix);

        return '<div style="text-align:center; margin-bottom:8px; line-height:1.5;">'
            .'<div style="font-size:15pt; font-weight:bold; letter-spacing:0.5pt;">'.$title.'</div>'
            .'<div style="font-size:10pt;">'.$sub.'</div>'
            .'</div>';
    }

    /** Template footer (signatories, certifications, legend) for a quarter's PDF/print. */
    public function footerHtml(ClassRecord $classRecord, ClassRecordQuarter $quarter): string
    {
        return view('class-record.quarter-footer', [
            'footer' => $this->footer->build($classRecord, $quarter),
        ])->render();
    }

    /** CIM 4.6 Rev 2 §3.3 percent → Grade Equivalent scale, with the cumulative formula note. */
    private function buildV2Legend(): string
    {
        $scale = [
            ['Excellent', '96–100', '1.00'],
            ['Very Good', '90–95.99', '1.25'], ['Very Good', '84–89.99', '1.50'],
            ['Good', '78–83.99', '1.75'], ['Good', '72–77.99', '2.00'],
            ['Satisfactory', '66–71.99', '2.25'], ['Satisfactory', '60–65.99', '2.50'],
            ['Fair', '55–59.99', '2.75'], ['Fair', '50–54.99', '3.00'],
            ['Failed on Condition', '40–49.99', '4.00'],
            ['Failed', 'Below 40', '5.00'],
        ];

        $parts = array_map(fn ($r) => '<span style="color:'.$this->adjColor($r[0]).';">'
            .htmlspecialchars($r[0]).': '.$r[1].'% = '.$r[2].'</span>', $scale);

        return '<div style="margin-top:5px; font-size:5.5pt; line-height:1.5;">'
            .'<b>Grading Scale (CIM 4.6):</b>&nbsp;'.implode(' &nbsp;|&nbsp; ', $parts)
            .'<br><b>Final Grade (Q2–Q4):</b> (Current Quarter GE × 2/3) + (Previous Quarter Final Grade × 1/3), '
            .'truncated to 3 decimals, then transmuted: 1.000–1.125 = 1.00 | 1.126–1.375 = 1.25 | 1.376–1.625 = 1.50 | '
            .'1.626–1.875 = 1.75 | 1.876–2.125 = 2.00 | 2.126–2.375 = 2.25 | 2.376–2.625 = 2.50 | 2.626–2.875 = 2.75 | '
            .'2.876–3.500 = 3.00 | 3.501–4.500 = 4.00 | 4.501–5.000 = 5.00'
            .'</div>';
    }

    private function buildStanineLegend(array $stanine): string
    {
        $groups = [];
        foreach ($stanine as $row) {
            $adj = $row['adjectival_equivalent'];
            $pct = (int) $row['percentage'];
            $ge = (float) $row['grade_equivalent'];
            if (! isset($groups[$adj])) {
                $groups[$adj] = ['minPct' => $pct, 'maxPct' => $pct, 'minGE' => $ge, 'maxGE' => $ge];
            } else {
                $groups[$adj]['minPct'] = min($groups[$adj]['minPct'], $pct);
                $groups[$adj]['maxPct'] = max($groups[$adj]['maxPct'], $pct);
                $groups[$adj]['minGE'] = min($groups[$adj]['minGE'], $ge);
                $groups[$adj]['maxGE'] = max($groups[$adj]['maxGE'], $ge);
            }
        }

        $order = ['Excellent', 'Very Good', 'Good', 'Satisfactory', 'Fair', 'Failed on Condition', 'Failed'];

        $out = '<div style="margin-top:5px; font-size:5.5pt; line-height:1.5;">';
        $out .= '<b>Grading Scale:</b>&nbsp;';
        $parts = [];
        foreach ($order as $adj) {
            if (! isset($groups[$adj])) {
                continue;
            }
            $g = $groups[$adj];
            $color = $this->adjColor($adj);
            $parts[] = '<span style="color:'.$color.';">'
                .htmlspecialchars($adj).': '
                .$g['minPct'].'–'.$g['maxPct'].'%'
                .' (GE '.number_format($g['minGE'], 3).'–'.number_format($g['maxGE'], 3).')'
                .'</span>';
        }
        $out .= implode(' &nbsp;|&nbsp; ', $parts);
        $out .= '</div>';

        return $out;
    }

    private function adjColor(string $adj): string
    {
        $a = strtolower($adj);
        if ($a === 'excellent' || $a === 'very good') {
            return '#059669';
        }
        if ($a === 'good' || $a === 'satisfactory') {
            return '#2563eb';
        }
        if ($a === 'fair') {
            return '#d97706';
        }
        if (str_contains($a, 'condition')) {
            return '#ea580c';
        }
        if ($a === 'failed') {
            return '#dc2626';
        }

        return '#64748b';
    }
}
