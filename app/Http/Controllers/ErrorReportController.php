<?php

namespace App\Http\Controllers;

use App\Models\ErrorReport;
use App\Services\ErrorReportService;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ErrorReportController extends Controller
{
    public function __construct(private ErrorReportService $service)
    {
    }

    // ── MIS management index ──────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $filters = $request->only(['status', 'priority', 'search']);

        $reports = $this->service->filteredQuery($filters)
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/Index', [
            'reports'  => $reports,
            'misList'  => $this->service->misList(),
            'filters'  => $filters,
            'counts'   => [
                'open'        => ErrorReport::where('status', 'open')->count(),
                'in_progress' => ErrorReport::where('status', 'in_progress')->count(),
                'resolved'    => ErrorReport::where('status', 'resolved')->count(),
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

        $filters = $request->only(['status', 'priority', 'search', 'date_from', 'date_to']);

        $reports = $this->service->filteredQuery($filters)
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/PrintLog', [
            'reports' => $reports,
            'filters' => $filters,
        ]);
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
        $reports = ErrorReport::where('user_id', Auth::id())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($r) => $this->service->mapReport($r));

        return Inertia::render('ErrorReports/My', [
            'reports' => $reports,
        ]);
    }

    // ── Evidence check (does what the user saw correspond to a real fault?) ──

    public function evaluate(Request $request, \App\Services\ErrorReports\ErrorEvidenceService $evidence): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'activity'   => 'nullable|array|max:20',
            'activity.*' => 'array',
            'reference'  => 'nullable|string|max:100',
        ]);

        return response()->json($evidence->evaluate($request->user(), $data['activity'] ?? [], $data['reference'] ?? null));
    }

    // ── Submit a new report ───────────────────────────────────────────────────

    public function store(Request $request): \Illuminate\Http\JsonResponse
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
        ], [
            'description.min' => 'Please describe what you were doing and what went wrong (at least 15 characters).',
        ]);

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
            'page_url'        => $data['page_url'] ?? null,
            'browser_info'    => $browserInfo,
            'screenshot_path' => $screenshotPath,
            'status'          => 'open',
            'priority'        => 'medium',
        ]);

        $report->load('reporter:id,name');

        $this->service->notifyMis($report);
        $report->load('reporter');
        $this->service->notifyReporter($report, 'submitted');

        return response()->json(['message' => "Error report {$reportNo} submitted. The MIS team will look into it."]);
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

        if (isset($data['status']) && $data['status'] === 'resolved' && $errorReport->status !== 'resolved') {
            $data['resolved_at'] = now();
        }
        if (isset($data['status']) && $data['status'] !== 'resolved') {
            $data['resolved_at'] = null;
        }

        $beforeStatus = $errorReport->status;
        $beforeNote   = $errorReport->action_taken;

        $errorReport->update($data);

        // Tell the reporter — in-app + email — when it moves (in progress / resolved / reopened) or MIS adds a note.
        $event = $this->service->reporterEvent($beforeStatus, $beforeNote, $errorReport);
        if ($event) {
            $this->service->notifyReporter($errorReport, $event);
            if ($event === 'resolved') {
                $errorReport->forceFill(['reporter_notified_at' => now()])->save();
            }
        }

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
