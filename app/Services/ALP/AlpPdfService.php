<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpAttendance;
use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpMembership;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\ALP\AlpSession;
use App\Models\DigitalSignature;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\ALP\AlpNameFormatter;
use App\Services\DigitalSignatureService;
use Carbon\Carbon;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class AlpPdfService
{
    public function __construct(
        private DigitalSignatureService $signatureService,
        private \App\Services\StudentSignature\ClassListSigningService $classList,
        private \App\Services\ALP\AlpOfficerResolver $officerResolver,
        private \App\Services\StudentSignature\OfficerFormSigningService $officerForms,
    ) {}


    /**
     * One dedicated Blade view per official PSHS-00-F-DSA-XX form, matched
     * field-for-field against the controlled document. Replaces the old
     * single generic `document-content.blade.php` conditional.
     */
    private const DOCUMENT_VIEWS = [
        'application' => 'alp.forms.document-24',
        'constitution' => 'alp.forms.document-25',
        'adviser_acceptance' => 'alp.forms.document-26',
        'officers' => 'alp.forms.document-27',
        'officer_certification' => 'alp.forms.document-28',
        'class_list' => 'alp.forms.document-29',
        'calendar' => 'alp.forms.document-30',
        'risk_plan' => 'alp.forms.document-32',
    ];

    /** Official forms printed on landscape sheets (DSA-27 and DSA-29). */
    private const LANDSCAPE_DOCUMENT_TYPES = ['officers', 'class_list'];

    /**
     * Letters whose five/three 400-character justified sections plus the
     * six-name signature block must still fit one sheet in DejaVu Sans, so
     * they print with 12mm top / 15mm bottom margins instead of 25.4mm. The
     * landscape officers list (DSA-27) shares them: its height is the scarcest.
     */
    private const COMPACT_MARGIN_DOCUMENT_TYPES = ['application', 'adviser_acceptance', 'officers'];
    private const COMPACT_MARGIN_TOP_MM = 12;
    private const COMPACT_MARGIN_BOTTOM_MM = 15;

    public function document(AlpDocument $document): string
    {
        return $this->render(
            $this->documentHtml($document),
            in_array($document->document_type, self::LANDSCAPE_DOCUMENT_TYPES, true),
            in_array($document->document_type, self::COMPACT_MARGIN_DOCUMENT_TYPES, true),
        );
    }

    /** The form's HTML (before it becomes a PDF). The Official Class List also carries each member's e-signature. */
    public function documentHtml(AlpDocument $document): string
    {
        $document->loadMissing($this->cycleRelations('cycle'));
        $cycle = $document->cycle;
        $view = self::DOCUMENT_VIEWS[$document->document_type] ?? null;
        abort_unless($view, 404, 'No form template registered for this document type.');

        $officerMap = $this->officerForms->signaturesFor($cycle); // one query, shared by the form's signatures and the cover QR
        $shared = [
            'signatories' => $this->resolveSignatories($cycle),
            'signatureImages' => $this->resolveSignatureImages($cycle),
            'signatureDates' => $this->resolveSignatureDates($cycle),
        ];
        $data = $this->documentViewData($document, $cycle, $shared, $officerMap) + ['sigFooter' => $this->sigFooter($cycle, $officerMap)];

        return view($view, $data)->render();
    }

    /**
     * Everything one official form's view needs. The single-form PDF and the QMS package both go through here, so a form can
     * never print differently in the two (the package once left the students' signatures off the Official Class List).
     *
     * @param  array<string,mixed>  $shared  cycle-wide data (signatories, signature images/dates)
     * @return array<string,mixed>
     */
    private function documentViewData(AlpDocument $document, AlpProgramCycle $cycle, array $shared, array $officerMap): array
    {
        $data = $shared + [
            'document' => $document,
            'cycle' => $cycle,
            'formCode' => $this->formCode($document->form_code, $document->version_no, $document->revision_no),
        ];
        $data += $this->officerSignatureData($document, $officerMap);
        if ($document->document_type === 'class_list') {
            $data['memberSignatures'] = $this->classList->signedMap($cycle);
            $data['classListFooter'] = $this->classListFooter($cycle);
        }

        return $data;
    }

    /**
     * The President's/Treasurer's e-signatures on a form (DSA-24/25/26/30/34): the valid ones only. Their verification
     * is the cycle QR (sigFooter()), never a per-form QR. Forms without an officer slot get nothing.
     *
     * @return array{officerSignatures: array<string, array{image: ?string, signed_at: mixed}>}
     */
    private function officerSignatureData(AlpDocument|AlpReport $form, ?array $map = null): array
    {
        if (! $this->officerForms->slotsOn($form)) {
            return ['officerSignatures' => []];
        }

        $entries = ($map ?? $this->officerForms->signaturesFor($form->cycle))[\App\Services\StudentSignature\OfficerFormSigningService::key($form)] ?? [];
        $valid = array_filter($entries, fn ($e) => $e['valid'] && $e['image']);

        return ['officerSignatures' => array_map(fn ($e) => ['image' => $e['image'], 'signed_at' => $e['signed_at']], $valid)];
    }

    /** "N of M members e-signed" + a QR to the public verification page; null until at least one student has signed. */
    private function classListFooter(AlpProgramCycle $cycle): ?array
    {
        $progress = $this->classList->progress($cycle);
        if ($progress['signed'] === 0) {
            return null;
        }
        $url = \Illuminate\Support\Facades\URL::signedRoute('document.verify.doc', ['type' => 'alp-class-list', 'id' => $cycle->id]);
        \App\Services\Signature\SignedPdfRegistry::tagDocument('alp-class-list', $cycle->id);

        return [
            'qr' => base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($url)),
            'url' => $url,
            'signed' => $progress['signed'],
            'total' => $progress['total'],
        ];
    }

    public function consentForm(AlpMembership $membership, ?AlpActivity $activity = null): string
    {
        $membership->loadMissing(['student', 'enrollment.section', 'cycle.program', 'cycle.schoolYear', 'cycle.adviser']);

        return $this->render(view('alp.forms.consent-31', [
            'membership' => $membership,
            'cycle' => $membership->cycle,
            'activity' => $activity,
            'signatories' => $this->resolveSignatories($membership->cycle),
            'signatureImages' => $this->resolveSignatureImages($membership->cycle),
            'signatureDates' => $this->resolveSignatureDates($membership->cycle),
            'sigFooter' => $this->sigFooter($membership->cycle),
            'formCode' => 'PSHS-00-F-DSA-31-Ver02-Rev0',
        ])->render());
    }

    public function attendanceGrid(AlpProgramCycle $cycle, string $month): string
    {
        $cycle->loadMissing(['program', 'schoolYear', 'adviser', 'coordinator']);
        $start = Carbon::parse($month.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $members = $cycle->memberships()->where('status', 'active')
            ->with('student:id,firstname,lastname,middlename,sex')
            ->orderBy('id')->get()
            ->each(fn ($m) => $m->student?->append('full_name'));

        $sessions = AlpSession::where('alp_program_cycle_id', $cycle->id)
            ->whereBetween('session_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('session_date')->get();

        $records = AlpAttendance::whereIn('alp_session_id', $sessions->pluck('id'))
            ->whereIn('alp_membership_id', $members->pluck('id'))
            ->get()
            ->groupBy('alp_membership_id')
            ->map(fn ($rows) => $rows->keyBy('alp_session_id'));

        return $this->render(view('alp.forms.attendance-33-grid', [
            'cycle' => $cycle,
            'members' => $members,
            'sessions' => $sessions,
            'records' => $records,
            'month' => $start,
            'signatories' => $this->resolveSignatories($cycle),
            'signatureImages' => $this->resolveSignatureImages($cycle),
            'signatureDates' => $this->resolveSignatureDates($cycle),
            'sigFooter' => $this->sigFooter($cycle),
            'formCode' => 'PSHS-00-F-DSA-33-Ver02-Rev0',
        ])->render());
    }

    /** The ALP Notices register (audit): one row per notice, on the official letterhead. */
    public function noticesRegister(array $notices, string $schoolYearName, ?string $filterLabel = null): string
    {
        return $this->renderWithLetterhead(view('alp.notices-register', compact('notices', 'schoolYearName', 'filterLabel'))->render(), true);
    }

    /** A consolidated ALP report (SWR-2026-0075): one row per club, landscape on the official letterhead. */
    public function consolidatedReport(array $report, string $schoolYearName): string
    {
        return $this->renderWithLetterhead(view('alp.consolidated-report', ['report' => $report, 'schoolYearName' => $schoolYearName])->render(), true);
    }

    /** SWR-2026-0078: one adviser's SEAAP result (the IPCR supporting document). */
    public function seaapResult(\App\Models\Seaap\Period $period, array $result): string
    {
        return $this->renderWithLetterhead(view('alp.seaap.result', compact('period', 'result'))->render());
    }

    /** SWR-2026-0078: every club's SEAAP ratings for a semester. */
    public function seaapSummary(\App\Models\Seaap\Period $period, array $report): string
    {
        return $this->renderWithLetterhead(view('alp.seaap.summary', compact('period', 'report'))->render(), true);
    }

    public function membersList(array $members, string $schoolYearName, ?string $filterLabel = null): string
    {
        return $this->renderWithLetterhead(view('alp.members-list', compact('members', 'schoolYearName', 'filterLabel'))->render());
    }

    public function unassignedList(array $students, string $schoolYearName, ?string $filterLabel = null): string
    {
        return $this->renderWithLetterhead(view('alp.unassigned-list', compact('students', 'schoolYearName', 'filterLabel'))->render());
    }

    /**
     * Consolidated PSHS-00-F-DSA-30 for every ALP of a school year: all advisers'
     * planned activities collated in the official column layout (plus the ALP name).
     */
    public function calendarSummary(SchoolYear $schoolYear, ?string $semester = null): string
    {
        $activities = AlpActivity::query()
            ->whereHas('cycle', fn ($q) => $q->where('school_year_id', $schoolYear->id))
            ->when($semester, fn ($q) => $q->where('semester', $semester))
            ->with('cycle.program:id,code,name')
            ->orderBy('start_date')->orderBy('start_time')
            ->get();
        $dsaChief = $this->dsaChiefHolder();

        return $this->render(view('alp.forms.calendar-summary', [
            'schoolYear' => $schoolYear,
            'semester' => $semester,
            'activities' => $activities,
            'dsaChief' => AlpNameFormatter::format($dsaChief?->name, $dsaChief),
            'formCode' => 'PSHS-00-F-DSA-30-Ver02-Rev0',
        ])->render(), true);
    }

    public function package(AlpProgramCycle $cycle): string
    {
        return $this->render($this->packageHtml($cycle));
    }

    /** The accreditation package's HTML (before it becomes a PDF). */
    public function packageHtml(AlpProgramCycle $cycle): string
    {
        $cycle->loadMissing($this->cycleRelations());
        $signatories = $this->resolveSignatories($cycle);
        $signatureImages = $this->resolveSignatureImages($cycle);
        $signatureDates = $this->resolveSignatureDates($cycle);
        $shared = ['signatories' => $signatories, 'signatureImages' => $signatureImages, 'signatureDates' => $signatureDates];
        $officerMap = $this->officerForms->signaturesFor($cycle);

        // Package order must follow the PSHS numeric form sequence, not
        // creation order — form_code strings ("PSHS-00-F-DSA-24" .. "-32")
        // sort correctly as plain strings since every code in range has the
        // same digit width.
        $sections = $cycle->documents->sortBy('form_code')
            ->map(function ($document) use ($cycle, $shared, $officerMap) {
                $view = self::DOCUMENT_VIEWS[$document->document_type] ?? null;
                if (! $view) {
                    return null; // e.g. parent_consent, which is printed per-member instead.
                }
                $rendered = view($view, $this->documentViewData($document, $cycle, $shared, $officerMap))->renderSections();

                return [
                    'html' => $rendered['content'] ?? '',
                    'formCode' => $this->formCode($document->form_code, $document->version_no, $document->revision_no),
                    'landscape' => in_array($document->document_type, self::LANDSCAPE_DOCUMENT_TYPES, true),
                    'compactMargins' => in_array($document->document_type, self::COMPACT_MARGIN_DOCUMENT_TYPES, true),
                ];
            })
            ->filter()
            ->values();

        $sigFooter = $this->sigFooter($cycle, $officerMap);

        return view('alp.forms._bundle', compact('cycle', 'sections', 'sigFooter'))->render();
    }

    private const REPORT_VIEWS = [
        'financial' => 'alp.forms.report-34-financial',
        'accomplishment' => 'alp.forms.report-35-accomplishment',
        'attendance_summary' => 'alp.forms.report-36-attendance-summary',
        'coordinator' => 'alp.forms.report-37-coordinator',
        'attendance_infractions' => 'alp.forms.report-attendance-infractions',
        'activity_proposal' => 'alp.forms.activity-proposal-01',
        'activity_report' => 'alp.forms.activity-report-06',
    ];

    public function report(AlpReport $report): string
    {
        // Non-QMS report types (adviser_evaluation, ...) keep the old generic layout on a landscape sheet.
        return $this->render($this->reportHtml($report), ! isset(self::REPORT_VIEWS[$report->report_type]));
    }

    /** The report's HTML (before it becomes a PDF). */
    public function reportHtml(AlpReport $report): string
    {
        $report->loadMissing($this->cycleRelations('cycle'));
        $report->loadMissing(['preparer:id,name', 'reviewer:id,name']);
        $view = self::REPORT_VIEWS[$report->report_type] ?? null;

        if (! $view) {
            return view('alp.report', ['report' => $report, 'cycle' => $report->cycle])->render();
        }

        $officerMap = $this->officerForms->signaturesFor($report->cycle);
        $signing = app(AlpReportSigningService::class);
        $printed = $signing->printed($report);

        return view($view, [
            'report' => $report,
            'cycle' => $report->cycle,
            'signatories' => $this->resolveSignatories($report->cycle),
            // Only the signatures given for THIS report print on it (never the club's accreditation signatures).
            'signatureImages' => $printed['images'],
            'signatureDates' => $printed['dates'],
            'sigFooter' => $signing->footer($report),
            'formCode' => $this->formCode($report->form_code, $report->version_no, $report->revision_no),
        ] + $this->officerSignatureData($report, $officerMap) + $this->activityFormData($report))->render();
    }

    /** Extra data of the Activity Proposal / Report views: the footer as printed on the Word forms, the other signers' names, the snapshots. */
    private function activityFormData(AlpReport $report): array
    {
        if (! $report->isActivityForm()) {
            return [];
        }
        $signing = app(AlpReportSigningService::class);
        $forms = app(AlpActivityFormService::class);
        $names = [];
        foreach (['cid_chief', 'accountant', 'budget_officer', 'fad_chief'] as $stage) {
            $holder = $signing->holder($report->cycle, $stage);
            $names[$stage] = $holder ? AlpNameFormatter::format($holder->name, $holder) : null;
        }
        $photos = collect($report->data['photos'] ?? [])->map(fn ($p) => ['uri' => $forms->photoDataUri($report->cycle, (string) $p['file_id']), 'caption' => $p['caption'] ?? ''])->filter(fn ($p) => $p['uri'])->values()->all();

        return ['formFooterText' => AlpActivityFormService::footerCode($report), 'stageNames' => $names, 'photoUris' => $photos];
    }

    /**
     * Daily per-session attendance slip — a different real workflow from the
     * official monthly PSHS-00-F-DSA-33 grid (attendanceGrid() below), which
     * is the actual controlled form. This one is an internal print-out for a
     * single day's roll call and intentionally carries no PSHS control number.
     */
    public function attendance(AlpSession $session): string
    {
        $session->loadMissing([
            'cycle.program', 'cycle.schoolYear', 'cycle.adviser',
            'attendance.membership.student', 'attendance.membership.enrollment.section',
        ]);

        return $this->render(view('alp.attendance', compact('session'))->render(), true);
    }

    /**
     * mPDF refuses a single WriteHTML() string longer than PHP's pcre.backtrack_limit (1,000,000 by default).
     * A big club's accreditation package (many members, base64 signature images repeated on every form)
     * goes past that, so lift the limit to fit this document and put it back afterwards.
     */
    private function writeHtml(Mpdf $mpdf, string $html): void
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) max((int) $previous, strlen($html) * 2));

        try {
            $mpdf->WriteHTML($html);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }
    }

    private function render(string $html, bool $landscape = false, bool $compactMargins = false): string
    {
        $topMargin = $compactMargins ? self::COMPACT_MARGIN_TOP_MM : 25.4;
        $bottomMargin = $compactMargins ? self::COMPACT_MARGIN_BOTTOM_MM : 25.4;
        $mpdf = new Mpdf([
            'format' => 'A4'.($landscape ? '-L' : ''),
            'margin_left' => 25.4, 'margin_right' => 25.4, 'margin_top' => $topMargin, 'margin_bottom' => $bottomMargin,
            'tempDir' => sys_get_temp_dir(),
            // Montserrat (stands in for Century Gothic on the package cover) is added to mPDF's own font
            // tables — replacing them would change the font of every other page.
            'fontDir' => array_merge((new ConfigVariables)->getDefaults()['fontDir'], [storage_path('fonts')]),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                'montserrat' => ['R' => 'Montserrat-Regular.ttf', 'B' => 'Montserrat-Bold.ttf', 'I' => 'Montserrat-Italic.ttf'],
            ],
        ]);
        // Disabled: mPDF's default table auto-shrink silently shrank the whole
        // signature table's font whenever a long role label (e.g. "Assistant
        // CID Chief for Student Affairs/DSA Chief") didn't fit its 50%-width
        // cell, making that table's font inconsistent with the rest of the
        // form. Long role labels should wrap onto a second line instead.
        $mpdf->shrink_tables_to_fit = 0;
        $this->writeHtml($mpdf, $html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * Same repeating letterhead used for WFH accomplishment printing and other
     * list-report PDFs (e.g. ITJobRequestPdfService::exportList) — full-width
     * header/footer images on every page, with content padded independently.
     */
    /** Portrait page in the standard form margins, without letterhead. */
    public function plain(string $html): string
    {
        return $this->render($html);
    }

    /** Portrait page on the campus letterhead (used by the ALP certificate). */
    public function withLetterhead(string $html): string
    {
        return $this->renderWithLetterhead($html);
    }

    private function renderWithLetterhead(string $html, bool $landscape = false): string
    {
        $headerPath = public_path('images/report_header.jpeg');
        $footerPath = public_path('images/report_footer.jpeg');
        $pageWidthMm = $landscape ? 297 : 210;

        $headerInfo = @getimagesize($headerPath);
        $footerInfo = @getimagesize($footerPath);
        $headerMm = $headerInfo ? round(($headerInfo[1] / $headerInfo[0]) * $pageWidthMm) + 3 : 36;
        $footerMm = $footerInfo ? round(($footerInfo[1] / $footerInfo[0]) * $pageWidthMm) + 3 : 36;

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4'.($landscape ? '-L' : ''),
            'margin_left' => 0, 'margin_right' => 0,
            'margin_top' => $headerMm, 'margin_bottom' => $footerMm,
            'margin_header' => 0, 'margin_footer' => 0,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter('<img src="'.$footerPath.'" style="width:100%; display:block;">');
        $this->writeHtml($mpdf, $html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    private function formCode(?string $code, ?int $versionNo, ?int $revisionNo): string
    {
        if (! $code) {
            return '';
        }

        return $code.'-Ver'.str_pad((string) ($versionNo ?? 2), 2, '0', STR_PAD_LEFT).'-Rev'.($revisionNo ?? 0);
    }

    /**
     * Resolves the signatories every official ALP form needs beyond the
     * cycle's own adviser/coordinator columns. The President (head officer, see
     * AlpOfficerResolver) is printed under the program's own title (default
     * "ALP President", Debate Circle "Prime Minister"); the Treasurer is
     * matched by position text. The Registrar is whoever most recently
     * certified an officer for this cycle, else the pinned Campus Registrar
     * (config alp.registrar_email). The DSA Chief is the current holder of
     * the Supervisory ACIDSA designation (Faculty Loading), and the Campus
     * Director is whoever holds the OCD role.
     */
    public function resolveSignatories(AlpProgramCycle $cycle): array
    {
        $cycle->loadMissing(['program', 'officers.membership.student', 'officers.certifier']);
        $officers = $cycle->officers->sortBy('sort_order');
        $president = $this->officerResolver->officerFor($cycle, 'president');
        $treasurer = $this->officerResolver->officerFor($cycle, 'treasurer');
        $registrarOfficer = $this->registrarCertifiedOfficer($officers);
        // The printed name is always the pinned Campus Registrar, whichever of her accounts (or a stand-in) certified.
        $registrar = $this->campusRegistrar() ?? $registrarOfficer?->certifier;

        $dsaChief = $this->dsaChiefHolder();
        // The Director may sign from any of their OCD accounts; the name printed is the account that signed.
        $campusDirector = $this->resolveStageSignatures($cycle)['campus_director']?->signer ?? $this->campusDirector();

        return [
            'adviser' => AlpNameFormatter::format($cycle->adviser?->name, $cycle->adviser),
            'adviser_surname' => AlpNameFormatter::surname($cycle->adviser?->name),
            'adviser_designation' => $cycle->adviser?->position ?: 'ALP Adviser',
            'coordinator' => AlpNameFormatter::format($cycle->coordinator?->name, $cycle->coordinator),
            'president' => AlpNameFormatter::format($president?->membership?->student?->full_name),
            'president_title' => $cycle->headOfficerTitle(),
            'treasurer' => AlpNameFormatter::format($treasurer?->membership?->student?->full_name),
            'registrar' => AlpNameFormatter::format($registrar?->name, $registrar),
            'registrar_certified_at' => $registrarOfficer?->certified_at?->format('F j, Y'),
            'dsa_chief' => AlpNameFormatter::format($dsaChief?->name, $dsaChief),
            'campus_director' => AlpNameFormatter::format($campusDirector?->name, $campusDirector),
        ];
    }

    /**
     * Resolves each of resolveSignatories()'s 5 roles to the signature image
     * actually captured at signing time, so printed forms show a real
     * signature instead of a blank line wherever that role holder has an
     * e-signature on file and has actually signed for THIS cycle.
     *
     * Deliberately does not fall back to "whoever currently holds the role"
     * for dsa_chief/campus_director — those are resolved by CURRENT
     * designation/role holder (see dsaChiefHolder()/campusDirector() above),
     * which can drift from who actually signed a given historical cycle. If
     * the current holder isn't the one the DigitalSignature record names,
     * no image is shown rather than risk attributing someone else's
     * signature to the name printed on the form.
     */
    public function resolveSignatureImages(AlpProgramCycle $cycle): array
    {
        return array_map(
            fn (?DigitalSignature $sig) => $sig?->signer
                ? $this->signatureService->getImageDataUriFromPath($sig->signer->electronic_signature)
                : null,
            $this->resolveStageSignatures($cycle),
        );
    }

    /**
     * When each role actually signed — the same matching rule as the images
     * (a role only gets a date when the stored signer is the person printed
     * on the form), so a stamp is never shown for someone else's signature.
     *
     * @return array<string, \Illuminate\Support\Carbon|null>
     */
    public function resolveSignatureDates(AlpProgramCycle $cycle): array
    {
        return array_map(fn (?DigitalSignature $sig) => $sig?->signed_at, $this->resolveStageSignatures($cycle));
    }

    /** @return array<string, DigitalSignature|null> role => signature whose signer matches the printed signatory */
    private function resolveStageSignatures(AlpProgramCycle $cycle): array
    {
        $cycle->loadMissing(['adviser', 'coordinator', 'officers']);

        $cycleSignatures = DigitalSignature::where('signable_type', AlpProgramCycle::class)
            ->where('signable_id', $cycle->id)
            ->with(['signer:id,name,position,electronic_signature', 'signer.roles'])
            ->orderBy('id')
            ->get()
            ->keyBy(fn (DigitalSignature $sig) => $sig->metadata['stage'] ?? null);

        $registrarOfficer = $this->registrarCertifiedOfficer($cycle->officers);
        $registrarSignature = $registrarOfficer
            ? DigitalSignature::where('signable_type', AlpOfficer::class)
                ->where('signable_id', $registrarOfficer->id)
                ->where('signer_id', $registrarOfficer->certified_by)
                ->with('signer:id,electronic_signature')
                ->orderByDesc('id')
                ->get()
                ->first(fn (DigitalSignature $sig) => ($sig->metadata['stage'] ?? null) === 'registrar_certification')
            : null;

        $matching = fn (?DigitalSignature $sig, ?User $expectedSigner) => ($sig && $sig->signer && $expectedSigner
            && (int) $sig->signer_id === (int) $expectedSigner->id) ? $sig : null;

        $director = $cycleSignatures->get('campus_director');

        return [
            'adviser' => $matching($cycleSignatures->get('adviser_submission'), $cycle->adviser),
            'coordinator' => $matching($cycleSignatures->get('alp_coordinator'), $cycle->coordinator),
            'dsa_chief' => $matching($cycleSignatures->get('acid_student_affairs'), $this->dsaChiefHolder()),
            'campus_director' => $director?->signer?->hasRole('OCD') ? $director : null,
            'registrar' => $registrarSignature?->signer ? $registrarSignature : null,
        ];
    }

    /**
     * Uniform "Digitally Signed Document" footer data (QR → the cycle's verification page), or null while unsigned.
     * The count and the page also cover the ALP officers' e-signatures on the cycle's forms; those are students, so
     * once any exist the QR carries a signed URL (the page lists their names only for a valid signature).
     */
    private function sigFooter(AlpProgramCycle $cycle, ?array $officerMap = null): ?array
    {
        $officers = collect($officerMap ?? $this->officerForms->signaturesFor($cycle))->flatten(1)->where('valid', true)->count();
        $params = ['type' => 'alp-cycle', 'id' => $cycle->id];
        $url = $officers > 0 ? \Illuminate\Support\Facades\URL::signedRoute('document.verify.doc', $params) : route('document.verify.doc', $params);

        $footer = $this->signatureService->documentFooter(AlpProgramCycle::class, $cycle->id, $url);
        if ($officers === 0) {
            return $footer;
        }

        return [
            'qr' => $footer['qr'] ?? base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($url)),
            'url' => $url,
            'count' => ($footer['count'] ?? 0) + $officers,
        ];
    }

    /**
     * The officer whose certification counts as the Campus Registrar's own — the latest one certified by the Registrar's
     * personal or office account (config alp.registrar_signer_emails). A certification by anyone else (e.g. an
     * Administrator) is never presented as the Registrar's.
     *
     * @param  \Illuminate\Support\Collection<int, AlpOfficer>  $officers
     */
    private function registrarCertifiedOfficer($officers): ?AlpOfficer
    {
        $emails = (array) config('alp.registrar_signer_emails', []);
        $ids = $emails ? User::whereIn('email', $emails)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

        return $officers->filter(fn ($o) => $o->certified_at && in_array((int) $o->certified_by, $ids, true))
            ->sortByDesc('certified_at')->first();
    }

    /** The pinned Campus Registrar signatory — several accounts hold the Registrar role, so it is looked up by configured email. */
    private function campusRegistrar(): ?User
    {
        $email = config('alp.registrar_email');

        return $email ? User::where('email', $email)->where('status', '<>', 'inactive')->first() : null;
    }

    private function dsaChiefHolder(): ?User
    {
        return app(AlpAccessService::class)->dsaChiefHolder();
    }

    private function campusDirector(): ?User
    {
        return app(AlpAccessService::class)->campusDirector();
    }

    private function cycleRelations(string $prefix = ''): array
    {
        $p = $prefix ? $prefix.'.' : '';

        return [
            $p.'program', $p.'schoolYear', $p.'adviser', $p.'coordinator',
            $p.'memberships.student', $p.'memberships.enrollment.section',
            $p.'officers.membership.student', $p.'officers.membership.enrollment.section',
            $p.'activities', $p.'financialEntries',
            $p.'approvalSnapshots.user',
        ];
    }
}
