<?php

namespace App\Http\Controllers;

use App\Models\ErrorReport;
use App\Services\ErrorReportService;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\TableExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ErrorReportController extends Controller
{
    private const FILTER_KEYS = ['status', 'priority', 'search', 'evidence', 'assignee', 'classification', 'date_from', 'date_to', 'sort', 'dir'];

    public function __construct(private ErrorReportService $service)
    {
    }

    // ── MIS management index ──────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $filters = $request->only(self::FILTER_KEYS);
        // Bugs are the default tab; help requests (no evidence of a fault) live on their own tab.
        $filters['kind'] = $request->input('kind') === 'help_request' ? 'help_request' : 'bug';

        $reports = $this->service->filteredQuery($filters)
            ->paginate(\App\Support\PerPage::resolve(20))
            ->withQueryString()
            ->through(fn ($r) => $this->service->mapReport($r, true));

        $ofKind = fn () => ErrorReport::where('kind', $filters['kind']);

        return Inertia::render('ErrorReports/Index', [
            'reports'  => $reports,
            'misList'  => $this->service->misList(),
            'classifications' => ErrorReport::whereNotNull('classification')->distinct()->orderBy('classification')->pluck('classification'),
            'filters'  => $filters,
            'counts'   => [
                'open'        => $ofKind()->where('status', 'open')->count(),
                'in_progress' => $ofKind()->where('status', 'in_progress')->count(),
                'resolved'    => $ofKind()->where('status', 'resolved')->count(),
            ],
            // Unresolved work per tab, for the tab badges.
            'kindCounts' => [
                'bug'          => ErrorReport::where('kind', 'bug')->where('status', '!=', 'resolved')->count(),
                'help_request' => ErrorReport::where('kind', 'help_request')->where('status', '!=', 'resolved')->count(),
            ],
        ]);
    }

    // ── Analytics dashboard ───────────────────────────────────────────────────

    public function dashboard(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $stats = $this->service->dashboardStats($request->only(['range', 'date_from', 'date_to']));

        return Inertia::render('ErrorReports/Dashboard', [
            'stats'   => $stats,
            'filters' => [
                'range'     => $stats['range'],
                'date_from' => $stats['date_from'],
                'date_to'   => $stats['date_to'],
            ],
        ]);
    }

    // ── Print ──────────────────────────────────────────────────────────────────

    public function printLog(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $filters = $request->only([...self::FILTER_KEYS, 'kind']);

        $reports = $this->service->filteredQuery($filters)
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/PrintLog', [
            'reports' => $reports,
            'filters' => $filters,
        ]);
    }

    public function export(Request $request)
    {
        $this->authorize('error-reports.manage');

        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        $filters = $request->only([...self::FILTER_KEYS, 'kind']);

        $data = $this->service->filteredQuery($filters)->limit(TableExport::LIMIT)->get()->map(fn ($r) => [
            $r->report_no, ($r->kind ?? 'bug') === 'help_request' ? 'Help request' : 'Bug', $r->title, $r->reporter?->name, $r->reporter?->position,
            $r->priority, $r->status, $r->evidence_level, $r->classification, $r->assignee?->name, (int) ($r->affected_count ?? 1), $r->page_url,
            $r->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i'), $r->resolved_at?->timezone('Asia/Manila')->format('Y-m-d H:i'), $r->action_taken,
        ])->all();

        AuditLogger::log([
            'action' => 'report.exported',
            'new_values' => ['report' => 'error_reports', 'format' => $format, 'rows' => count($data), 'filters' => array_filter($filters)],
        ]);

        return TableExport::download($format, 'error-reports', 'Error reports',
            ['Report no.', 'Kind', 'Title', 'Reporter', 'Position', 'Priority', 'Status', 'Evidence', 'Classification', 'Assigned to', 'Affected', 'Page', 'Filed', 'Resolved', 'Action taken'],
            $data);
    }

    public function printSummary(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        return Inertia::render('ErrorReports/PrintSummary', [
            'stats' => $this->service->dashboardStats($request->only(['range', 'date_from', 'date_to'])),
        ]);
    }

    // ── Reporter's own history ────────────────────────────────────────────────

    public function myReports(): Response
    {
        $reports = ErrorReport::with('events')->where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/My', [
            'reports' => $reports,
        ]);
    }

    // ── Evidence check (does what the user saw correspond to a real fault?) ──

    public function evaluate(Request $request, \App\Services\ErrorReports\ErrorEvidenceService $evidence, \App\Services\ErrorReports\ActivitySanitizer $sanitizer): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'activity'   => 'nullable|array|max:20',
            'activity.*' => 'array',
            'reference'  => 'nullable|string|max:100',
        ]);

        return response()->json($evidence->evaluate($request->user(), $sanitizer->clean($data['activity'] ?? []), $data['reference'] ?? null));
    }

    // ── Submit a new report ───────────────────────────────────────────────────

    public function store(Request $request, \App\Services\ErrorReports\ErrorEvidenceService $evidenceService, \App\Services\ErrorReports\ActivitySanitizer $sanitizer): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'title'                => 'required|string|max:255',
            'description'          => [
                'required', 'string', 'min:15', 'max:5000',
                // At least 3 words, and never just the auto-captured reference/page text.
                function ($attribute, $value, $fail) {
                    $text = trim((string) $value);
                    if (count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY)) < 3
                        || preg_match('/^Reference:\s*\S+\s*(\R\s*Page:.*)?$/isu', $text)) {
                        $fail('Please describe what you were doing and what went wrong (at least a short sentence).');
                    }
                },
            ],
            'page_url'             => 'nullable|string|max:500',
            'browser_info'         => 'nullable|array',
            'error_context'        => 'nullable|array',
            'error_context.status' => 'nullable|integer',
            'error_context.code'      => 'nullable|string|max:100',
            'error_context.title'     => 'nullable|string|max:255',
            'error_context.message'   => 'nullable|string|max:1000',
            'error_context.reference' => 'nullable|string|max:100',
            'screenshot_b64'       => 'nullable|string',
            'kind'                 => 'nullable|in:bug,help_request',
            'activity'             => 'nullable|array|max:20',
            'activity.*'           => 'array',
            'reference'            => 'nullable|string|max:100',
            'distinct'             => 'nullable|boolean',
        ], [
            'description.min' => 'Please describe what you were doing and what went wrong (at least 15 characters).',
        ]);

        $user = $request->user();
        $kind = $data['kind'] ?? 'bug';
        // Query strings and fragments can carry names, tokens or ids: keep only the path.
        $pageUrl = isset($data['page_url']) ? (strtok($data['page_url'], '?#') ?: null) : null;
        // Stored text is rendered as a link for MIS, so only http(s) addresses are kept.
        if ($pageUrl !== null && ! preg_match('#^https?://#i', $pageUrl)) {
            $pageUrl = null;
        }
        $activity = $sanitizer->clean($data['activity'] ?? []);
        $evidence = $evidenceService->evaluate($user, $activity, $data['reference'] ?? null);

        // A bug needs proof that something failed; everything else is answered or filed as a help request.
        if ($kind === 'bug' && ! in_array($evidence['level'], ['server_confirmed', 'client_captured'], true)) {
            return response()->json([
                'message'      => $evidence['plain_answer']['body'] ?? 'We could not find an error on our side. Tell us what happened and we will help.',
                'kind'         => $evidence['kind'],
                'plain_answer' => $evidence['plain_answer'],
            ], 422);
        }

        if ($kind === 'help_request'
            && ErrorReport::where('user_id', $user->id)->where('kind', 'help_request')->where('created_at', '>=', now()->startOfDay())->count() >= 5) {
            return response()->json(['message' => 'You have sent several help requests today. Please wait for a reply before sending another.'], 422);
        }

        if ($kind === 'bug'
            && ErrorReport::where('user_id', $user->id)->where('kind', 'bug')->where('created_at', '>=', now()->startOfDay())->count() >= 20) {
            return response()->json(['message' => 'You have sent many reports today. Please wait for MIS to look at them before sending more.'], 422);
        }

        // Someone already reported this same fault: join that report instead of filing a new one.
        // "This is different" (distinct) opts out, so a separate problem is never swallowed.
        $existing = ($kind === 'bug' && empty($data['distinct'])) ? $this->service->findOpenDuplicate($evidence['fingerprint']) : null;
        if ($existing) {
            if ($existing->user_id !== $user->id && $existing->subscribers()->syncWithoutDetaching([$user->id])['attached']) {
                $existing->increment('affected_count');
                $this->service->refreshPriority($existing);
            }
            // Keep what this person wrote: it may describe a different trigger than the original report.
            $this->service->recordEvent($existing, 'me_too', $data['description'], $user->id);

            return response()->json([
                'duplicate' => true, 'report_no' => $existing->report_no,
                'message'   => "{$existing->report_no} already covers this. We added you to it and will tell you when it is fixed.",
            ]);
        }

        // The error panel's technical context travels inside browser_info (JSON) — no schema change.
        $browserInfo = $data['browser_info'] ?? null;
        if (! empty($data['error_context'])) {
            $browserInfo = array_merge($browserInfo ?? [], ['error' => array_filter(
                $data['error_context'], fn ($v) => $v !== null && $v !== ''
            )]);
        }

        $screenshotPath = null;
        if (! empty($data['screenshot_b64'])) {
            $screenshotPath = $this->service->storeScreenshot($data['screenshot_b64']);
        }

        $reportNo = $this->service->generateReportNo();

        $report = ErrorReport::create([
            'report_no'       => $reportNo,
            'user_id'         => Auth::id(),
            'title'           => $data['title'],
            'description'     => $data['description'],
            'page_url'        => $pageUrl,
            'browser_info'    => $browserInfo,
            'screenshot_path' => $screenshotPath,
            'status'          => 'open',
            'priority'        => 'medium',
            'kind'            => $kind,
            'evidence_level'  => $evidence['level'],
            'fingerprint'     => $kind === 'bug' ? $evidence['fingerprint'] : null,
            'occurrence_id'   => $evidence['occurrence_id'],
            'activity'        => $activity ?: null,
        ]);

        $this->service->recordEvent($report, 'received', null, $user->id);
        if ($evidence['level'] === 'server_confirmed') {
            $this->service->recordEvent($report, 'verified');
        }

        // AI analysis runs in the background; a failed dispatch must never lose the report.
        try {
            \App\Jobs\ErrorReports\TriageErrorReportJob::dispatch($report->id);
        } catch (\Throwable $e) {
            logger()->error('Failed to queue error report triage', ['report' => $report->report_no, 'error' => $e->getMessage()]);
        }

        $report->load('reporter:id,name');

        $this->service->notifyMis($report);
        $report->load('reporter');
        $this->service->notifyReporter($report, 'submitted');

        return response()->json(['message' => "Error report {$reportNo} submitted. The MIS team will look into it."]);
    }

    // ── "Me too": join someone else's open report instead of filing a new one ──

    public function meToo(Request $request, ErrorReport $errorReport): \Illuminate\Http\JsonResponse
    {
        if ($errorReport->kind !== 'bug' || ! in_array($errorReport->status, ['open', 'in_progress'], true)) {
            return response()->json(['message' => 'This report is no longer open.'], 422);
        }

        $userId = $request->user()->id;
        if ($errorReport->user_id !== $userId && $errorReport->subscribers()->syncWithoutDetaching([$userId])['attached']) {
            $errorReport->increment('affected_count');
            $this->service->refreshPriority($errorReport);
        }

        return response()->json(['affected_count' => $errorReport->fresh()->affected_count]);
    }

    // ── Reporter says an automatic answer did not help ────────────────────────

    public function reopen(Request $request, ErrorReport $errorReport): \Illuminate\Http\JsonResponse
    {
        abort_unless($errorReport->user_id === $request->user()->id, 403);

        if ($errorReport->status !== 'resolved' || $errorReport->resolution !== 'guidance') {
            return response()->json(['message' => 'This report cannot be reopened.'], 422);
        }

        $errorReport->update(['status' => 'open', 'resolution' => null, 'resolved_at' => null, 'reporter_notified_at' => null]);
        $this->service->recordEvent($errorReport, 'reopened', null, $request->user()->id);
        $errorReport->load('reporter');
        $this->service->notifyMis($errorReport);

        return response()->json(['message' => 'Thanks — the MIS team will take a look.']);
    }

    // ── MIS updates a report (status, priority, action, assignee) ────────────

    public function update(Request $request, ErrorReport $errorReport): RedirectResponse
    {
        $this->authorize('error-reports.manage');

        $data = $request->validate([
            'status'       => 'sometimes|in:open,in_progress,resolved',
            'priority'     => 'sometimes|in:low,medium,high,critical',
            'assigned_to'  => 'sometimes|nullable|exists:users,id',
            'action_taken' => 'sometimes|nullable|string|max:5000',
        ]);

        $this->service->applyManagerUpdate($errorReport, $data, Auth::id());

        return back()->with('success', 'Report updated.');
    }

    // ── Screenshot proxy (serves S3 file privately) ───────────────────────────

    public function screenshot(ErrorReport $errorReport)
    {
        // Reporter or MIS can view
        $user = Auth::user();
        $isMis = $user->hasPermission('error-reports.manage');
        if (! $isMis && $errorReport->user_id !== $user->id) {
            abort(403);
        }

        if (! $errorReport->screenshot_path) {
            abort(404);
        }

        $content  = Storage::disk('s3')->get($errorReport->screenshot_path);
        $mimeType = Storage::disk('s3')->mimeType($errorReport->screenshot_path) ?: 'image/png';

        return response($content, 200)->header('Content-Type', $mimeType);
    }
}
