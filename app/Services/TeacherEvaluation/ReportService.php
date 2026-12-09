<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Support\Carbon;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use App\Models\DigitalSignature;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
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

    // ── Release signature ───────────────────────────────────────────────────

    /**
     * What the CID Chief's release signature prints as: image, name, title, date and a QR to /verify/{token}.
     *
     * @return array{name:string, title:string, signed_at:?string, signature_uri:?string, qr_svg_base64:string, verify_url:string}|null
     */
    public function releaseSignatureBlock(?DigitalSignature $sig): ?array
    {
        if (! $sig) {
            return null;
        }
        $sig->loadMissing('signer');
        $url = route('document.verify', $sig->verification_token);
        \App\Services\Signature\SignedPdfRegistry::tagToken($sig->verification_token);

        return [
            'name' => $sig->metadata['signer_name'] ?? ($sig->signer ? app(PersonNameFormatter::class)->formal($sig->signer) : ''),
            'title' => 'Chief, Curriculum and Instruction Division',
            'signed_at' => DigitalSignatureService::formatSignedAt($sig->signed_at),
            // The image copied at signing time; the signer's current image only for signatures made before freezing existed.
            'signature_uri' => isset($sig->metadata['signature_image_key'])
                ? app(DigitalSignatureService::class)->getImageDataUriFromPath($sig->metadata['signature_image_key'])
                : ($sig->signer ? app(DigitalSignatureService::class)->getSignatureDataUri($sig->signer) : null),
            'qr_svg_base64' => base64_encode(QrCode::format('svg')->size(90)->margin(1)->generate($url)),
            'verify_url' => $url,
        ];
    }

    /**
     * One block per DISTINCT release signature among these results (oldest first), each with the number of results it
     * covers, so a partial re-release never credits one signer's signature to another's results.
     *
     * @return list<array<string,mixed>>
     */
    public function releaseSignatureBlocks($results): array
    {
        $counts = collect($results)->pluck('release_signature_id')->filter()->countBy();
        if ($counts->isEmpty()) {
            return [];
        }

        return DigitalSignature::with('signer')->whereIn('id', $counts->keys())->orderBy('id')->get()
            ->map(fn (DigitalSignature $sig) => $this->releaseSignatureBlock($sig) + ['count' => (int) $counts[$sig->id]])
            ->values()->all();
    }

    /** Just the names and latest date, for Inertia props and emails (a block carries a QR and a signature image: PDF only). */
    public function signatureLine(array $blocks): ?array
    {
        if (! $blocks) {
            return null;
        }

        return ['name' => collect($blocks)->pluck('name')->unique()->implode(' & '), 'signed_at' => collect($blocks)->last()['signed_at']];
    }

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
            'release_signature' => $forTeacher ? $this->releaseSignatureBlock($result->releaseSignature) : null,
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
            'release_signatures' => $releasedOnly ? $this->releaseSignatureBlocks($results) : [],
            'overall' => $this->scoring->round($this->results->rollup($results)['overall']),
            'remarks' => $results->map(function ($r) use ($releasedOnly) {
                $rem = $releasedOnly ? $this->teacherFacing($r)[1] : $this->approvedRemarks($r);

                return $rem ? ['subject' => $r->subject?->name, 'positive' => $rem['positive'], 'suggestions' => $rem['suggestions']] : null;
            })->filter()->values()->all(),
        ];
    }

    /**
     * @param  bool  $withComments  add the anonymous individual student comments as an annex. Same rule everywhere:
     *                              hidden comments are dropped, a class under the respondent minimum is "withheld",
     *                              and a released result reads from its frozen release snapshot.
     */
    public function consolidatedData(Period $period, ?User $head, bool $releasedOnly, bool $withComments = false, ?array $onlyTeacherIds = null): array
    {
        $low = (float) config('teacher_evaluation.low_rating_threshold');
        $sections = $period->form->sections()->get(['id', 'number', 'title']);

        $results = Result::with(['teacher:id,name', 'subject:id,name'])->where('period_id', $period->id)
            ->when($releasedOnly, fn ($q) => $q->whereNotNull('released_at'))->get()
            ->filter(fn ($r) => $r->teacher
                && ($onlyTeacherIds === null || in_array((int) $r->teacher_id, $onlyTeacherIds, true))
                && (! $head || $this->units->isInUnitOf($head, $r->teacher)));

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

        $data = [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name],
            'sections' => $sections->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'title' => $s->title])->all(),
            'units' => $units,
            'release_signatures' => $releasedOnly ? $this->releaseSignatureBlocks($results) : [],
        ];
        if ($withComments) {
            $data['annex'] = $this->commentsAnnex($results, $releasedOnly);
        }

        return $data;
    }

    /**
     * Headline figures for a unit head's release email, for exactly the teachers resolved to them.
     *
     * @param  list<int>  $teacherIds
     * @return array{unit_names:list<string>, teachers:int, results:int, mean:?float, below_threshold:int, signed_by:?string, signed_at:?string}
     */
    public function unitReleaseStats(Period $period, array $teacherIds): array
    {
        $data = $this->consolidatedData($period, null, true, false, $teacherIds);
        $units = collect($data['units']);
        $rows = $units->flatMap(fn ($u) => $u['rows']);

        return [
            'unit_names' => $units->pluck('name')->values()->all(),
            'teachers' => $rows->pluck('teacher_id')->unique()->count(),
            'results' => $rows->count(),
            'mean' => $this->scoring->round($this->scoring->weightedOverall(
                $rows->filter(fn ($r) => $r['gwa'] !== null)->map(fn ($r) => ['mean' => $r['gwa'], 'weight' => $r['respondents']])->all()
            )),
            'below_threshold' => $rows->where('low', true)->count(),
            'signed_by' => $this->signatureLine($data['release_signatures'])['name'] ?? null,
            'signed_at' => $this->signatureLine($data['release_signatures'])['signed_at'] ?? null,
        ];
    }

    /**
     * One block per teacher/subject, grouped and ordered exactly like the consolidated table, so the annex reads
     * straight after it.
     *
     * @param  \Illuminate\Support\Collection<int, Result>  $results
     * @return list<array{name:string, rows:list<array<string,mixed>>}>
     */
    private function commentsAnnex($results, bool $releasedOnly): array
    {
        return $results->groupBy(fn ($r) => $this->units->unitFor($r->teacher)?->name ?? 'Unassigned')
            ->map(fn ($group, $name) => [
                'name' => $name,
                'rows' => $group->sortBy(fn ($r) => $r->teacher->name.'|'.$r->subject?->name)->values()->map(function ($r) use ($releasedOnly) {
                    $comments = $releasedOnly ? $this->teacherFacing($r)[0] : $this->moderation->teacherComments($r);

                    return [
                        'teacher' => $r->teacher->name,
                        'subject' => $r->subject?->name,
                        'grade_level' => (int) $r->grade_level,
                        'respondents' => (int) $r->respondent_count,
                        'withheld' => ! $r->comments_visible_to_teacher,
                        'comments' => ['strengths' => $comments['strengths'] ?? [], 'suggestions' => $comments['suggestions'] ?? []],
                    ];
                })->all(),
            ])->sortBy(fn ($u) => $u['name'] === 'Unassigned' ? 'zzz' : $u['name'])->values()->all();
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

        return [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name],
            'rows' => $rows,
            'release_signatures' => $this->releaseSignatureBlocks(Result::where('period_id', $period->id)->whereNotNull('release_signature_id')->get(['id', 'release_signature_id'])),
        ];
    }

    /** The consolidated report as HR receives it: released results only, remarks from the release snapshot. */
    public function filingConsolidatedData(Period $period): array
    {
        return $this->consolidatedData($period, null, true, true);   // HR receives the comments annex too (released snapshot only)
    }

    /** The R-13-CID-206 packet: cover, consolidated report, then per-teacher conference record and approved plan. Landscape. */
    public function filingPacketPdf(Period $period): string
    {
        $data = $this->followUpData($period);
        $chunks = [
            view('teacher-evaluation.pdf.filing_cover', ['d' => $data + ['file_code' => 'R-13-CID-206', 'filed_on' => now()->format('F j, Y')]])->render(),
            self::PAGE_BREAK,
            ...$this->consolidatedChunks($this->filingConsolidatedData($period)),
        ];
        foreach ($data['rows'] as $row) {
            $chunks[] = self::PAGE_BREAK;
            $chunks[] = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
        }

        return $this->writePdf($chunks, 'L');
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

    public function consolidatedPdf(Period $period, ?User $head, bool $releasedOnly, bool $withComments = false, ?array $onlyTeacherIds = null): string
    {
        return $this->writePdf($this->consolidatedChunks($this->consolidatedData($period, $head, $releasedOnly, $withComments, $onlyTeacherIds)), 'L');
    }

    /**
     * The consolidated report as separate HTML pieces: the summary table, then (when comments are included) the
     * annex with one piece per teacher. mPDF refuses any single string over pcre.backtrack_limit (1 MB); a period
     * with thousands of student comments is far past that, so the annex can never be one string.
     *
     * @return list<string>
     */
    private function consolidatedChunks(array $d): array
    {
        $chunks = [view('teacher-evaluation.pdf.consolidated', ['d' => $d])->render()];
        if (empty($d['annex'])) {
            return $chunks;
        }

        $chunks[] = self::PAGE_BREAK;
        $chunks[] = view('teacher-evaluation.pdf.partials.annex_head', ['d' => $d])->render();
        foreach ($d['annex'] as $unit) {
            $chunks[] = view('teacher-evaluation.pdf.partials.annex_unit', ['name' => $unit['name']])->render();
            foreach ($unit['rows'] as $row) {
                $chunks[] = view('teacher-evaluation.pdf.partials.annex_teacher', ['r' => $row])->render();
            }
        }

        return $chunks;
    }

    public function completionPdf(Period $period): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.completion', ['d' => $this->completionData($period)])->render()]);
    }

    private const PAGE_BREAK = '<pagebreak />';

    /** mPDF's own ceiling per WriteHTML() call is pcre.backtrack_limit (1,000,000); stay clear of it. */
    private const MAX_CHUNK_BYTES = 900000;

    /** @param string[] $pages one string per page; a page break is added between them */
    private function pdf(array $pages, string $orientation = 'P'): string
    {
        $chunks = [];
        foreach (array_values($pages) as $i => $page) {
            if ($i > 0) {
                $chunks[] = self::PAGE_BREAK;
            }
            $chunks[] = $page;
        }

        return $this->writePdf($chunks, $orientation);
    }

    /** @param string[] $chunks self-contained HTML pieces (or PAGE_BREAK), written to mPDF one at a time */
    private function writePdf(array $chunks, string $orientation = 'P'): string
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
            'margin_left' => 12, 'margin_right' => 12,
            'margin_top' => $hInfo ? round(($hInfo[1] / $hInfo[0]) * $width) + 5 : 35,
            'margin_bottom' => $fInfo ? round(($fInfo[1] / $fInfo[0]) * $width) + 5 : 25,
            'margin_header' => 0, 'margin_footer' => 0,
            // One typeface across every evaluation PDF. Inter is ADDED to mPDF's own font tables: replacing
            // them would change the fallback fonts for any character Inter lacks.
            'fontDir' => array_merge((new ConfigVariables)->getDefaults()['fontDir'], [storage_path('fonts')]),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                'inter' => ['R' => 'Inter-Regular.ttf', 'B' => 'Inter-Bold.ttf', 'I' => 'Inter-Italic.ttf', 'BI' => 'Inter-BoldItalic.ttf'],
            ],
            'default_font' => 'inter', 'default_font_size' => 9,
        ]);
        // mPDF's table auto-shrink silently shrinks a wide table's font, which made one page's text smaller than
        // the next. Column widths are fixed in the templates instead, so type stays one size throughout.
        $mpdf->shrink_tables_to_fit = 0;
        if ($hInfo) {
            $mpdf->SetHTMLHeader('<img src="'.$header.'" style="width:100%;display:block;">');
        }
        if ($fInfo) {
            $mpdf->SetHTMLFooter('<img src="'.$footer.'" style="width:100%;display:block;">');
        }
        $mpdf->WriteHTML(view('teacher-evaluation.pdf.style')->render(), HTMLParserMode::HEADER_CSS);
        foreach ($chunks as $chunk) {
            if (strlen($chunk) > self::MAX_CHUNK_BYTES) {
                throw new \RuntimeException('A single report section is too large to render ('.strlen($chunk).' bytes).');
            }
            $mpdf->WriteHTML($chunk, HTMLParserMode::HTML_BODY);
        }

        return $mpdf->Output('', 'S');
    }

    // ── Excel ───────────────────────────────────────────────────────────────

    public function consolidatedXlsx(Period $period, ?User $head, bool $releasedOnly): string
    {
        $d = $this->consolidatedData($period, $head, $releasedOnly, true);
        $headers = array_merge(['Unit', 'Teacher', 'Grade', 'Subject', 'Respondents'],
            array_map(fn ($s) => 'Section '.$s['number'], $d['sections']), ['GWA', 'Positive remarks', 'Suggestions']);
        $rows = [];
        foreach ($d['units'] as $u) {
            foreach ($u['rows'] as $r) {
                $rows[] = array_merge([$u['name'], $r['teacher'], $r['grade_level'], $r['subject'], $r['respondents']], $r['sections'], [$r['gwa'], $r['positive'], $r['suggestions']]);
            }
        }

        $comments = [];
        foreach ($d['annex'] as $u) {
            foreach ($u['rows'] as $r) {
                if ($r['withheld']) {
                    $comments[] = [$u['name'], $r['teacher'], $r['grade_level'], $r['subject'], 'Withheld', "Fewer than ".config('teacher_evaluation.min_respondents_for_comments')." respondents"];
                    continue;
                }
                foreach (['strengths' => 'Strength', 'suggestions' => 'Suggestion'] as $key => $label) {
                    foreach ($r['comments'][$key] as $text) {
                        $comments[] = [$u['name'], $r['teacher'], $r['grade_level'], $r['subject'], $label, $text];
                    }
                }
            }
        }

        return $this->xlsx('Consolidated', $headers, $rows, ['Comments', ['Unit', 'Teacher', 'Grade', 'Subject', 'Type', 'Comment'], $comments]);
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

    /** @param array{0:string,1:array,2:array}|null $second optional extra sheet: [title, headers, rows] */
    private function xlsx(string $title, array $headers, array $rows, ?array $second = null): string
    {
        $book = new Spreadsheet();
        $this->fillSheet($book->getActiveSheet(), $title, $headers, $rows);
        if ($second) {
            $this->fillSheet($book->createSheet(), $second[0], $second[1], $second[2], wrapLast: true);
        }
        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'tev');
        (new Xlsx($book))->save($path);
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function fillSheet($ws, string $title, array $headers, array $rows, bool $wrapLast = false): void
    {
        $ws->setTitle(mb_substr($title, 0, 31));
        // Every text cell is written as an explicit string. The default binder turns a value that starts with
        // "=", "+", "-" or "@" into a formula, and student comments (and AI remarks) are free text, so a comment
        // like =HYPERLINK(...) would otherwise run when CID opens the file.
        foreach (array_merge([$headers], $rows) as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).($r + 1);
                if (is_string($value)) {
                    $ws->setCellValueExplicit($coord, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $ws->setCellValue($coord, $value);
                }
            }
        }
        $last = $ws->getHighestColumn();
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true);
        foreach (range('A', $last) as $col) {
            $ws->getColumnDimension($col)->setAutoSize(true);
        }
        if ($wrapLast) {
            // A long comment column would auto-size to thousands of pixels: cap it and wrap.
            $ws->getColumnDimension($last)->setAutoSize(false)->setWidth(90);
            $ws->getStyle($last.'2:'.$last.max(2, $ws->getHighestRow()))->getAlignment()->setWrapText(true)->setVertical('top');
        }
    }
}
