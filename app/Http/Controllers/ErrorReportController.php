<?php

namespace App\Http\Controllers;

use App\Models\ErrorReport;
use App\Models\User;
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
    // MIS personnel IDs (Junlou=1, Michael=2)
    private const MIS_USER_IDS = [1, 2];

    public function __construct(private ErrorReportService $service)
    {
    }

    // ── MIS management index ──────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $this->authorize('error-reports.manage');

        $query = ErrorReport::with(['reporter:id,name,position', 'assignee:id,name'])
            ->orderByRaw("FIELD(status,'open','in_progress','resolved')")
            ->orderByRaw("FIELD(priority,'critical','high','medium','low')")
            ->orderByDesc('created_at');

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($priority = $request->input('priority')) {
            $query->where('priority', $priority);
        }
        if ($search = $request->input('search')) {
            $query->where(fn ($q) =>
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('report_no', 'like', "%{$search}%")
                  ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            );
        }

        $reports = $query->get()->map(fn ($r) => $this->service->mapReport($r));

        $misList = User::whereIn('id', self::MIS_USER_IDS)->get(['id', 'name']);

        return Inertia::render('ErrorReports/Index', [
            'reports'  => $reports,
            'misList'  => $misList,
            'filters'  => $request->only(['status', 'priority', 'search']),
            'counts'   => [
                'open'        => ErrorReport::where('status', 'open')->count(),
                'in_progress' => ErrorReport::where('status', 'in_progress')->count(),
                'resolved'    => ErrorReport::where('status', 'resolved')->count(),
            ],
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

    // ── Submit a new report ───────────────────────────────────────────────────

    public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'title'          => 'required|string|max:255',
            'description'    => 'required|string|max:5000',
            'page_url'       => 'nullable|string|max:500',
            'browser_info'   => 'nullable|array',
            'screenshot_b64' => 'nullable|string',
        ]);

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
            'browser_info'    => $data['browser_info'] ?? null,
            'screenshot_path' => $screenshotPath,
            'status'          => 'open',
            'priority'        => 'medium',
        ]);

        $report->load('reporter:id,name');

        $this->service->notifyMis($report);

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

        $errorReport->update($data);

        // Notify reporter when resolved
        if (isset($data['status']) && $data['status'] === 'resolved') {
            $reporter = $errorReport->reporter;
            if ($reporter) {
                NotificationService::notifyUser(
                    $reporter,
                    'Error Report',
                    $errorReport->report_no,
                    'Resolved',
                    route('error-reports.my'),
                );
            }
        }

        return back()->with('success', 'Report updated.');
    }

    // ── Screenshot proxy (serves S3 file privately) ───────────────────────────

    public function screenshot(ErrorReport $errorReport)
    {
        // Reporter or MIS can view
        $user = Auth::user();
        $isMis = in_array($user->id, self::MIS_USER_IDS) || $user->isSuperAdmin();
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
