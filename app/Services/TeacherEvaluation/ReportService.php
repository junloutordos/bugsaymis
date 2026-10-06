<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Support\Carbon;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportService
{
    public function __construct(
        private ResultService $results,
        private ModerationService $moderation,
        private ScoringService $scoring,
        private UnitResolver $units,
        private MonitoringService $monitoring,
    ) {}

    // ── Data ────────────────────────────────────────────────────────────────

    public function dateRange(Period $period): string
    {
        if (! $period->opens_on || ! $period->closes_on) {
            return '';
        }
        $a = Carbon::parse($period->opens_on);
        $b = Carbon::parse($period->closes_on);
        if ($a->isSameDay($b)) {
            return $a->format('F j, Y');
        }

        return $a->isSameMonth($b)
            ? $a->format('F j').'–'.$b->format('j, Y')
            : $a->format('F j, Y').' – '.$b->format('F j, Y');
    }

    public function resultSheetData(Result $result, bool $forTeacher): array
    {
        $result->loadMissing('period');

        [$comments, $remarks] = $forTeacher
            ? $this->teacherFacing($result)
            : [$this->moderation->visibleComments($result), $this->approvedRemarks($result)];

        $sheet = $this->results->sheet($result);
        if ($forTeacher) {
            unset($sheet['breakdown']); // per-section figures can single out one respondent
        }

        return $sheet + [
            'period' => ['name' => $result->period->name, 'range' => $this->dateRange($result->period)],
            'comments' => $comments,
            'comments_withheld' => $forTeacher && ! $result->comments_visible_to_teacher,
            'remarks' => $remarks,
        ];
    }

    public function teacherSummaryData(Period $period, User $teacher, bool $releasedOnly): array
    {
        $results = Result::with('subject:id,name')->where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->when($releasedOnly, fn ($q) => $q->whereNotNull('released_at'))->get()
            ->sortBy(fn ($r) => $r->subject?->name)->values();

        return [
            'teacher' => $teacher->name,
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period)],
            'rows' => $results->map(fn ($r) => [
                'subject' => $r->subject?->name, 'grade_level' => (int) $r->grade_level,
                'respondents' => (int) $r->respondent_count, 'gwa' => $this->scoring->round($r->gwa),
            ])->all(),
            'overall' => $this->scoring->round($this->results->rollup($results)['overall']),
            'remarks' => $results->map(function ($r) use ($releasedOnly) {
                $rem = $releasedOnly ? $this->teacherFacing($r)[1] : $this->approvedRemarks($r);

                return $rem ? ['subject' => $r->subject?->name, 'positive' => $rem['positive'], 'suggestions' => $rem['suggestions']] : null;
            })->filter()->values()->all(),
        ];
    }

    public function consolidatedData(Period $period, ?User $head, bool $releasedOnly): array
    {
        $low = (float) config('teacher_evaluation.low_rating_threshold');
        $sections = $period->form->sections()->get(['id', 'number', 'title']);

        $results = Result::with(['teacher:id,name', 'subject:id,name'])->where('period_id', $period->id)
            ->when($releasedOnly, fn ($q) => $q->whereNotNull('released_at'))->get()
            ->filter(fn ($r) => $r->teacher && (! $head || $this->units->isInUnitOf($head, $r->teacher)));

        $remarks = fn ($r) => $releasedOnly ? $this->teacherFacing($r)[1] : $this->approvedRemarks($r);

        $units = $results->groupBy(fn ($r) => $this->units->unitFor($r->teacher)?->name ?? 'Unassigned')
            ->map(fn ($group, $name) => [
                'name' => $name,
                'rows' => $group->sortBy(fn ($r) => $r->teacher->name.'|'.$r->subject?->name)->values()->map(fn ($r) => [
                    'result_id' => $r->id,
                    'teacher_id' => (int) $r->teacher_id,
                    'teacher' => $r->teacher->name,
                    'grade_level' => (int) $r->grade_level,
                    'subject' => $r->subject?->name,
                    'respondents' => (int) $r->respondent_count,
                    'sections' => $sections->map(fn ($s) => $this->scoring->round($r->section_scores[$s->id] ?? null))->all(),
                    'gwa' => $this->scoring->round($r->gwa),
                    'low' => $r->gwa !== null && $r->gwa < $low,
                    'positive' => $remarks($r)['positive'] ?? null,
                    'suggestions' => $remarks($r)['suggestions'] ?? null,
                ])->all(),
            ])->sortBy(fn ($u) => $u['name'] === 'Unassigned' ? 'zzz' : $u['name'])->values()->all();

        return [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name],
            'sections' => $sections->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'title' => $s->title])->all(),
            'units' => $units,
        ];
    }

    public function completionData(Period $period): array
    {
        return [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period)],
            'overview' => $this->monitoring->overview($period),
            'matrix' => $this->monitoring->matrix($period),
        ];
    }

    private function approvedRemarks(Result $result): ?array
    {
        return $result->remarks_status === 'approved'
            ? ['positive' => $result->remarks_positive, 'suggestions' => $result->remarks_suggestions]
            : null;
    }

    /**
     * What a teacher/AUH may read: the snapshot frozen at release; before release (previews only) the live
     * view with the small-class rule applied.
     *
     * @return array{0: array, 1: ?array}
     */
    private function teacherFacing(Result $result): array
    {
        $snapshot = $result->released_snapshot;
        if ($result->isReleased() && is_array($snapshot)) {
            return [$snapshot['comments'], $snapshot['remarks']];
        }

        return [
            $this->moderation->teacherComments($result),
            $result->comments_visible_to_teacher ? $this->approvedRemarks($result) : null,
        ];
    }

    /** One row per teacher for the filing packet. Conference notes and the teacher's comment are confidential and excluded. */
    public function followUpData(Period $period): array
    {
        // HR only ever receives what the teachers themselves have been shown: released results, approved plans.
        $teacherIds = Result::where('period_id', $period->id)->whereNotNull('released_at')->pluck('teacher_id')->unique();
        $teachers = User::whereIn('id', $teacherIds)->orderBy('name')->get();
        $conferences = Conference::where('period_id', $period->id)->get(['teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by', 'teacher_ack_at'])->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->with('actions')->get()->keyBy('teacher_id');
        $names = User::whereIn('id', $conferences->pluck('conducted_by')->merge($conferences->pluck('auh_id'))->filter()->unique())->pluck('name', 'id');

        $rows = $teachers->map(function (User $t) use ($conferences, $plans, $names) {
            $c = $conferences[$t->id] ?? null;
            $p = $plans[$t->id] ?? null;

            return [
                'teacher' => $t->name,
                'conference' => $c ? [
                    'status' => $c->status,
                    'held_at' => $c->held_at?->format('F j, Y g:i A'),
                    'venue' => $c->venue,
                    'conducted_by' => $names[$c->conducted_by] ?? null,
                    'auh' => $names[$c->auh_id] ?? null,
                    'acknowledged' => $c->teacher_ack_at !== null,
                ] : null,
                'plan' => $p ? [
                    'status' => $p->status,
                    'approved' => in_array($p->status, ['approved', 'completed'], true),
                    'actions' => ! in_array($p->status, ['approved', 'completed'], true) ? [] : $p->actions->map(fn ($a) => [
                        'focus' => $a->focus, 'action' => $a->action, 'timeline' => $a->timeline,
                        'due' => $a->due_date?->format('F j, Y'), 'status' => $a->status,
                    ])->all(),
                ] : null,
            ];
        })->values()->all();

        return ['period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name], 'rows' => $rows];
    }

    /** The consolidated report as HR receives it: released results only, remarks from the release snapshot. */
    public function filingConsolidatedData(Period $period): array
    {
        return $this->consolidatedData($period, null, true);
    }

    /** The R-13-CID-206 packet: cover, consolidated report, then per-teacher conference record and approved plan. Landscape. */
    public function filingPacketPdf(Period $period): string
    {
        $data = $this->followUpData($period);
        $pages = [
            view('teacher-evaluation.pdf.filing_cover', ['d' => $data + ['file_code' => 'R-13-CID-206', 'filed_on' => now()->format('F j, Y')]])->render(),
            view('teacher-evaluation.pdf.consolidated', ['d' => $this->filingConsolidatedData($period)])->render(),
        ];
        foreach ($data['rows'] as $row) {
            $pages[] = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
        }

        return $this->pdf($pages, 'L');
    }

    // ── PDF ─────────────────────────────────────────────────────────────────

    public function resultSheetPdf(Result $result, bool $forTeacher): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.result', ['d' => $this->resultSheetData($result, $forTeacher)])->render()]);
    }

    public function teacherPacketPdf(Period $period, User $teacher, bool $forTeacher = true): string
    {
        $pages = [view('teacher-evaluation.pdf.summary', ['d' => $this->teacherSummaryData($period, $teacher, $forTeacher)])->render()];
        $results = Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->when($forTeacher, fn ($q) => $q->whereNotNull('released_at'))->with('subject:id,name')->get()
            ->sortBy(fn ($r) => $r->subject?->name);
        foreach ($results as $r) {
            $pages[] = view('teacher-evaluation.pdf.result', ['d' => $this->resultSheetData($r, $forTeacher)])->render();
        }

        return $this->pdf($pages);
    }

    public function consolidatedPdf(Period $period, ?User $head, bool $releasedOnly): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.consolidated', [
            'd' => $this->consolidatedData($period, $head, $releasedOnly),
        ])->render()], 'L');
    }

    public function completionPdf(Period $period): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.completion', ['d' => $this->completionData($period)])->render()]);
    }

    /** @param string[] $pages */
    private function pdf(array $pages, string $orientation = 'P'): string
    {
        $landscape = $orientation === 'L';
        $width = $landscape ? 297 : 210;
        $header = public_path($landscape ? 'images/report_header_landscape.jpg' : 'images/report_header.jpeg');
        $footer = public_path($landscape ? 'images/report_footer_landscape.jpg' : 'images/report_footer.jpeg');
        $hInfo = @getimagesize($header);
        $fInfo = @getimagesize($footer);

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => $orientation,
            'tempDir' => sys_get_temp_dir(),
            'margin_left' => 10, 'margin_right' => 10,
            'margin_top' => $hInfo ? round(($hInfo[1] / $hInfo[0]) * $width) + 3 : 35,
            'margin_bottom' => $fInfo ? round(($fInfo[1] / $fInfo[0]) * $width) + 3 : 25,
            'margin_header' => 0, 'margin_footer' => 0,
        ]);
        if ($hInfo) {
            $mpdf->SetHTMLHeader('<img src="'.$header.'" style="width:100%;display:block;">');
        }
        if ($fInfo) {
            $mpdf->SetHTMLFooter('<img src="'.$footer.'" style="width:100%;display:block;">');
        }
        $mpdf->WriteHTML(implode('<pagebreak />', $pages));

        return $mpdf->Output('', 'S');
    }

    // ── Excel ───────────────────────────────────────────────────────────────

    public function consolidatedXlsx(Period $period, ?User $head, bool $releasedOnly): string
    {
        $d = $this->consolidatedData($period, $head, $releasedOnly);
        $headers = array_merge(['Unit', 'Teacher', 'Grade', 'Subject', 'Respondents'],
            array_map(fn ($s) => 'Section '.$s['number'], $d['sections']), ['GWA', 'Positive remarks', 'Suggestions']);
        $rows = [];
        foreach ($d['units'] as $u) {
            foreach ($u['rows'] as $r) {
                $rows[] = array_merge([$u['name'], $r['teacher'], $r['grade_level'], $r['subject'], $r['respondents']], $r['sections'], [$r['gwa'], $r['positive'], $r['suggestions']]);
            }
        }

        return $this->xlsx('Consolidated', $headers, $rows);
    }

    public function summaryXlsx(Period $period, ?User $head, bool $releasedOnly): string
    {
        $rows = [];
        foreach ($this->consolidatedData($period, $head, $releasedOnly)['units'] as $u) {
            foreach ($u['rows'] as $r) {
                $rows[] = [$u['name'], $r['teacher'], $r['subject'], $r['grade_level'], $r['respondents'], $r['gwa']];
            }
        }

        return $this->xlsx('Summary', ['Unit', 'Teacher', 'Subject', 'Grade', 'Respondents', 'GWA'], $rows);
    }

    public function completionXlsx(Period $period): string
    {
        $rows = array_map(fn ($r) => [$r['teacher'], $r['subject'], $r['section'], $r['grade_level'], $r['total'], $r['submitted'], $r['excused'], $r['pending']],
            $this->monitoring->matrix($period));

        return $this->xlsx('Completion', ['Teacher', 'Subject', 'Section', 'Grade', 'Total', 'Submitted', 'Excused', 'Pending'], $rows);
    }

    private function xlsx(string $title, array $headers, array $rows): string
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr($title, 0, 31));
        $ws->fromArray($headers, null, 'A1');
        if ($rows) {
            $ws->fromArray($rows, null, 'A2');
        }
        $last = $ws->getHighestColumn();
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true);
        foreach (range('A', $last) as $col) {
            $ws->getColumnDimension($col)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'tev');
        (new Xlsx($book))->save($path);
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
