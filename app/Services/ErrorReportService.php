<?php

namespace App\Services;

use App\Mail\ErrorReportResolvedDigestMail;
use App\Mail\ErrorReportStatusMail;
use App\Mail\ErrorReportSubmittedMail;
use App\Models\ErrorReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\NotifyMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class ErrorReportService
{
    public function dashboardStats(array $filters): array
    {
        ['from' => $from, 'to' => $to, 'range' => $range] = $this->resolveDateRange($filters);

        $base = ErrorReport::query();
        if ($from && $to) {
            $base->whereBetween('created_at', [$from, $to]);
        }

        $open       = (clone $base)->where('status', 'open')->count();
        $inProgress = (clone $base)->where('status', 'in_progress')->count();
        $resolved   = (clone $base)->where('status', 'resolved')->count();

        return [
            'range'              => $range,
            'date_from'          => $from?->toDateString(),
            'date_to'            => $to?->toDateString(),
            'summary'            => [
                'total'                 => (clone $base)->count(),
                'open'                  => $open,
                'in_progress'           => $inProgress,
                'resolved'              => $resolved,
                'critical_or_high_open' => (clone $base)->whereIn('priority', ['critical', 'high'])->where('status', '!=', 'resolved')->count(),
                'avg_resolution_hours'  => $this->avgResolutionHours(clone $base),
            ],
            'trend'              => $this->trendCounts(clone $base, $from, $to),
            'by_status'          => ['open' => $open, 'in_progress' => $inProgress, 'resolved' => $resolved],
            'by_priority'        => [
                'low'      => (clone $base)->where('priority', 'low')->count(),
                'medium'   => (clone $base)->where('priority', 'medium')->count(),
                'high'     => (clone $base)->where('priority', 'high')->count(),
                'critical' => (clone $base)->where('priority', 'critical')->count(),
            ],
            'top_pages'          => $this->topPages(clone $base),
            'unknown_page_count' => (clone $base)->whereNull('page_url')->count(),
            'workload'           => $this->workload(clone $base),
            'recent_unresolved'  => $this->recentUnresolved(clone $base),
        ];
    }

    private function resolveDateRange(array $filters): array
    {
        if (($filters['range'] ?? null) === 'all') {
            return ['from' => null, 'to' => null, 'range' => 'all'];
        }

        if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
            return [
                'from'  => Carbon::parse($filters['date_from'])->startOfDay(),
                'to'    => Carbon::parse($filters['date_to'])->endOfDay(),
                'range' => 'custom',
            ];
        }

        return [
            'from'  => Carbon::now()->subDays(29)->startOfDay(),
            'to'    => Carbon::now()->endOfDay(),
            'range' => 'custom',
        ];
    }

    private function avgResolutionHours(\Illuminate\Database\Eloquent\Builder $query): ?float
    {
        $avgSeconds = $query
            ->where('status', 'resolved')
            ->whereNotNull('resolved_at')
            ->select(DB::raw('AVG(TIMESTAMPDIFF(SECOND, created_at, resolved_at)) as avg_seconds'))
            ->value('avg_seconds');

        return $avgSeconds !== null ? round(((float) $avgSeconds) / 3600, 1) : null;
    }

    private function trendCounts(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $from, ?Carbon $to): array
    {
        $rows = $query
            ->select(DB::raw('DATE(created_at) as day'), DB::raw('COUNT(*) as count'))
            ->groupBy('day')
            ->pluck('count', 'day');

        if (! $from || ! $to) {
            return $rows
                ->map(fn ($count, $day) => ['date' => (string) $day, 'count' => (int) $count])
                ->values()
                ->all();
        }

        $trend  = [];
        $cursor = $from->copy()->startOfDay();
        $end    = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $key     = $cursor->toDateString();
            $trend[] = ['date' => $key, 'count' => (int) ($rows[$key] ?? 0)];
            $cursor->addDay();
        }

        return $trend;
    }

    private function topPages(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $query
            ->whereNotNull('page_url')
            ->select('page_url', DB::raw('COUNT(*) as count'))
            ->groupBy('page_url')
            ->orderByDesc('count')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['page_url' => $r->page_url, 'count' => (int) $r->count])
            ->all();
    }

    private function workload(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $this->misList()->map(fn ($user) => [
            'name'           => $user->name,
            'assigned_count' => (clone $query)->where('assigned_to', $user->id)->count(),
            'resolved_count' => (clone $query)->where('assigned_to', $user->id)->where('status', 'resolved')->count(),
        ])->all();
    }

    private function recentUnresolved(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $query
            ->whereIn('priority', ['critical', 'high'])
            ->where('status', '!=', 'resolved')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'report_no', 'title', 'priority', 'created_at'])
            ->map(fn ($r) => [
                'id'         => $r->id,
                'report_no'  => $r->report_no,
                'title'      => $r->title,
                'priority'   => $r->priority,
                'created_at' => $r->created_at->toIso8601String(),
            ])
            ->all();
    }

    public function filteredQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $query = ErrorReport::with(['reporter:id,name,position', 'assignee:id,name'])
            ->orderByRaw("FIELD(status,'open','in_progress','resolved')")
            ->orderByRaw("FIELD(priority,'critical','high','medium','low')")
            ->orderByDesc('created_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        if (! empty($filters['kind'])) {
            $query->where('kind', $filters['kind']);
        }
        if (! empty($filters['evidence'])) {
            $query->where('evidence_level', $filters['evidence']);
        }
        if (! empty($filters['classification'])) {
            $query->where('classification', $filters['classification']);
        }
        if (! empty($filters['assignee'])) {
            $filters['assignee'] === 'unassigned'
                ? $query->whereNull('assigned_to')
                : $query->where('assigned_to', (int) $filters['assignee']);
        }
        if (! empty($filters['search'])) {
            $search = addcslashes($filters['search'], '%_\\');
            $query->where(fn ($q) =>
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('report_no', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            );
        }
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        // Column sort replaces the default triage order; created_at is the tiebreaker.
        $sorts = ['report_no', 'title', 'priority', 'status', 'created_at', 'resolved_at', 'affected_count'];
        if (in_array($filters['sort'] ?? null, $sorts, true)) {
            $dir = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
            $query->reorder();
            if ($filters['sort'] === 'priority') {
                $query->orderByRaw("FIELD(priority,'low','medium','high','critical') {$dir}");
            } elseif ($filters['sort'] === 'status') {
                $query->orderByRaw("FIELD(status,'open','in_progress','resolved') {$dir}");
            } else {
                $query->orderBy($filters['sort'], $dir);
            }
            $query->orderByDesc('created_at');
        }

        return $query;
    }

    public function misList(array $columns = ['id', 'name']): \Illuminate\Support\Collection
    {
        return User::havingPermission('error-reports.manage')->get($columns);
    }

    /**
     * The MIS users who should be emailed or notified: misList() without departed or suspended accounts.
     * misList() itself keeps them, so past assignments and workload figures still show.
     */
    public function misRecipients(): \Illuminate\Support\Collection
    {
        return $this->misList(['id', 'name', 'email', 'status', 'suspended_at', 'suspended_until'])
            ->filter(fn (User $user) => $user->status !== 'inactive' && ! $user->isSuspended() && filled($user->email))
            ->values();
    }

    // ── Report lifecycle helpers ──────────────────────────────────────────────

    public function recordEvent(ErrorReport $report, string $type, ?string $body = null, ?int $actorId = null): \App\Models\ErrorReportEvent
    {
        return \App\Models\ErrorReportEvent::create([
            'error_report_id' => $report->id, 'type' => $type, 'body' => $body, 'actor_id' => $actorId, 'created_at' => now(),
        ]);
    }

    private const LEVELS = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

    /** Modules where a confirmed server fault is never lower than "high". */
    private const CRITICAL_MODULES = ['payroll', 'leave', 'class_records', 'scm', 'dtr'];

    /**
     * Turn a finished AI analysis into consequences. The model proposes; these rules decide, and only ever touch
     * priority, and — at high confidence, on help requests / clear duplicates — the report's own resolution.
     */
    public function applyTriageRules(ErrorReport $report): void
    {
        $report->refresh();
        $triage = $report->triage ?? [];
        if (! $triage) {
            return;
        }

        $this->applyPriority($report, $triage);

        if (! $this->mergeDuplicate($report, $triage)) {
            $this->autoResolveGuidance($report, $triage);
        }
    }

    /** Re-run only the priority rule (the affected-user count changed). */
    public function refreshPriority(ErrorReport $report): void
    {
        $report->refresh();
        if ($report->triage) {
            $this->applyPriority($report, $report->triage);
        }
    }

    private function applyPriority(ErrorReport $report, array $triage): void
    {
        // Once MIS has picked a report up, or chosen a priority themselves, their priority stands.
        if ($report->status !== 'open' || $report->events()->where('type', 'priority_set')->exists()) {
            return;
        }

        $level = self::LEVELS[$triage['severity'] ?? 'medium'] ?? 1;
        if ($report->evidence_level === 'server_confirmed' && in_array($triage['module_key'] ?? null, self::CRITICAL_MODULES, true)) {
            $level = max($level, self::LEVELS['high']);
        }
        if ((int) $report->affected_count >= 5) {
            $level = min($level + 1, self::LEVELS['critical']);
        }

        ErrorReport::whereKey($report->id)->where('status', 'open')->update(['priority' => array_search($level, self::LEVELS, true)]);
    }

    /** Reports this one could be a repeat of: the same fault, or the same title. The model is only shown these. */
    public function relatedReports(ErrorReport $report)
    {
        return ErrorReport::whereKeyNot($report->id)
            ->where(fn ($q) => $q->when($report->fingerprint, fn ($w) => $w->where('fingerprint', $report->fingerprint))->orWhere('title', $report->title))
            ->latest('id')->limit(5)->get(['id', 'report_no', 'title', 'status', 'kind', 'user_id']);
    }

    private function mergeDuplicate(ErrorReport $report, array $triage): bool
    {
        if (($triage['classification'] ?? null) !== 'duplicate' || ($triage['confidence'] ?? null) !== 'high' || empty($triage['duplicate_of'])) {
            return false;
        }

        // Only a related, same-kind, still-open report: a hallucinated or injected number must not merge anything.
        $related = $this->relatedReports($report)->firstWhere('report_no', $triage['duplicate_of']);
        $original = $related ? ErrorReport::find($related->id) : null;
        if (! $original || $original->status === 'resolved' || $original->kind !== $report->kind) {
            return false;
        }

        $note = "This is the same problem as {$original->report_no}. We added you to it and will tell you when it is fixed.";
        // Atomic: only if nobody (MIS) has touched the report since triage started.
        $claimed = ErrorReport::whereKey($report->id)->where('status', 'open')->update([
            'duplicate_of_id' => $original->id, 'status' => 'resolved', 'resolution' => 'duplicate',
            'resolved_at' => now(), 'action_taken' => $note,
        ]);
        if (! $claimed) {
            return false;
        }

        if ($report->user_id !== $original->user_id && $original->subscribers()->syncWithoutDetaching([$report->user_id])['attached']) {
            $original->increment('affected_count');
            $this->refreshPriority($original);
        }

        $report->refresh();
        $this->recordEvent($report, 'merged', $original->report_no);
        $report->load('reporter');
        $this->notifyReporter($report, 'note');

        return true;
    }

    /** True when the recorded activity contains a POST/PUT/PATCH/DELETE that came back 4xx/5xx. */
    private function activityHasFailedWrite(array $activity): bool
    {
        foreach ($activity as $event) {
            if (($event['t'] ?? null) === 'request'
                && in_array(strtoupper((string) ($event['method'] ?? '')), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
                && (int) ($event['status'] ?? 0) >= 400) {
                return true;
            }
        }

        return false;
    }

    /** A reply that mentions code, SQL, exceptions or other reports is never sent automatically. */
    private function replyIsSafeToSend(string $reply): bool
    {
        return ! preg_match('~(\bapp/|\bresources/|\bvendor/|\.php\b|\.vue\b|\bSQL|SQLSTATE|Exception\b|\bERR-\d|stack\s*trace)~i', $reply);
    }

    private function autoResolveGuidance(ErrorReport $report, array $triage): void
    {
        $reply = trim((string) ($triage['reporter_reply'] ?? ''));
        if ($report->kind !== 'help_request' || $report->status !== 'open' || $reply === ''
            || ($triage['confidence'] ?? null) !== 'high'
            || ! in_array($triage['classification'] ?? null, ['how_to', 'user_error', 'permission'], true)
            // A real server fault was recorded: a person looks at it, never an automatic answer.
            || $report->occurrence_id || $report->evidence_level === 'server_confirmed'
            // A save/delete the person attempted was refused: the model never sees the server's reason
            // (only the status is recorded), so a generic reply would hide a real blocker (ERR-2026-0199).
            || $this->activityHasFailedWrite($report->activity ?? [])
            || ! $this->replyIsSafeToSend($reply)) {
            return;
        }

        $claimed = ErrorReport::whereKey($report->id)->where('status', 'open')->update([
            'status' => 'resolved', 'resolution' => 'guidance', 'resolved_at' => now(),
            'action_taken' => $reply, 'reporter_notified_at' => now(),
        ]);
        if (! $claimed) {
            return;
        }

        $report->refresh();
        $this->recordEvent($report, 'guidance_sent', $reply);
        $report->load('reporter');
        $this->notifyReporter($report, 'resolved');
    }

    /** People who joined a report with "Me too" hear when it is fixed (in-app; the status email greets the original reporter). */
    public function notifySubscribers(ErrorReport $report): void
    {
        foreach ($report->subscribers()->where('status', '!=', 'inactive')->get() as $subscriber) {
            try {
                NotificationService::notifyUser(
                    $subscriber, 'Error Report', $report->report_no, 'Fixed', route('error-reports.my'),
                    'A problem you joined has been resolved.',
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to notify error report subscriber', ['report' => $report->report_no, 'user_id' => $subscriber->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** The oldest still-open bug report for this fingerprint, if any. */
    public function findOpenDuplicate(?string $fingerprint): ?ErrorReport
    {
        if (! $fingerprint) {
            return null;
        }

        return ErrorReport::where('fingerprint', $fingerprint)->where('kind', 'bug')
            ->whereIn('status', ['open', 'in_progress'])->whereNull('duplicate_of_id')->orderBy('id')->first();
    }

    public function generateReportNo(): string
    {
        $year   = now()->format('Y');
        $prefix = "ERR-{$year}";

        $seq = ErrorReport::where('report_no', 'like', "{$prefix}-%")
            ->select(DB::raw("MAX(CAST(SUBSTRING_INDEX(report_no, '-', -1) AS UNSIGNED)) as seq"))
            ->value('seq') ?? 0;

        return sprintf('%s-%04d', $prefix, $seq + 1);
    }

    public function storeScreenshot(string $dataUri): ?string
    {
        if (! preg_match('/^data:(image\/[a-z+]+);base64,(.+)$/', $dataUri, $matches)) {
            return null;
        }

        $mime = $matches[1];
        $ext  = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default      => 'png',
        };
        $decoded = base64_decode($matches[2]);
        if ($decoded === false) {
            return null;
        }

        $s3Key = 'error-reports/' . now()->format('Y/m') . '/' . Auth::id() . '_' . time() . '.' . $ext;
        Storage::disk('s3')->put($s3Key, $decoded);

        return $s3Key;
    }

    public function notifyMis(ErrorReport $report): void
    {
        $misUsers = $this->misRecipients();

        foreach ($misUsers as $mis) {
            try {
                Mail::to($mis->email)->queue(new ErrorReportSubmittedMail($report));
            } catch (\Throwable $e) {
                logger()->error('Failed to send error report email', ['user_id' => $mis->id, 'error' => $e->getMessage()]);
            }

            try {
                NotificationService::notifyUser(
                    $mis,
                    'Error Report',
                    $report->report_no,
                    'New report submitted by ' . ($report->reporter?->name ?? 'a user'),
                    // Land on the report's own tab with it found — help requests are not on the default Bugs tab.
                    route('error-reports.index', ['kind' => $report->kind, 'search' => $report->report_no]),
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to send error report notification', ['mis_id' => $mis->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Tell the reporter about their report: in-app (bell, live broadcast, web push) always, plus an email unless the
     * event is a bare note edit. $event: submitted | in_progress | resolved | reopened | note. Never throws — a
     * failed notification must not block the MIS update or the reporter's submission.
     */
    public function notifyReporter(ErrorReport $report, string $event): void
    {
        $reporter = $report->reporter;
        if (! $reporter || $reporter->status === 'inactive') {
            return;
        }

        $label = match ($event) {
            'submitted'   => 'Received',
            'in_progress' => 'In progress',
            'resolved'    => 'Resolved',
            'reopened'    => 'Reopened',
            default       => 'MIS added a note',
        };

        try {
            NotificationService::notifyUser(
                $reporter, 'Error Report', $report->report_no, $label, route('error-reports.my'),
                filled($report->action_taken) && $event !== 'submitted' ? \Illuminate\Support\Str::limit($report->action_taken, 200) : null,
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify error report reporter', ['report' => $report->report_no, 'error' => $e->getMessage()]);
        }

        if ($event === 'note' || blank($reporter->email)) {
            return;
        }
        try {
            Mail::to($reporter->email)->queue(new ErrorReportStatusMail($report, $event));
        } catch (\Throwable $e) {
            logger()->error('Failed to email error report reporter', ['report' => $report->report_no, 'error' => $e->getMessage()]);
        }
    }

    /**
     * One bell + one email for ALL of a reporter's resolved reports that were never announced (the catch-up command).
     * Returns false, sending nothing, when the reporter cannot be reached.
     *
     * @param  \Illuminate\Support\Collection<int,ErrorReport>  $reports
     */
    public function notifyResolvedDigest(User $reporter, \Illuminate\Support\Collection $reports): bool
    {
        if ($reports->isEmpty() || $reporter->status === 'inactive' || blank($reporter->email)) {
            return false;
        }

        $n = $reports->count();
        try {
            NotificationService::notifyUser(
                $reporter, 'Error Report', $n === 1 ? $reports->first()->report_no : "{$n} reports",
                'Resolved', route('error-reports.my'),
                $n === 1 ? null : $reports->pluck('report_no')->take(5)->implode(', ').($n > 5 ? ', …' : ''),
            );
        } catch (\Throwable $e) {
            logger()->error('Failed to notify error report digest', ['user_id' => $reporter->id, 'error' => $e->getMessage()]);
        }
        NotifyMail::to($reporter, 'requests')->queue(new ErrorReportResolvedDigestMail($reporter, $reports->values()));

        return true;
    }

    /**
     * Which reporter event, if any, a save produced. $before is the status/note before the update.
     * One save sends at most one message; a save that changes nothing visible to the reporter sends none.
     */
    public function reporterEvent(string $beforeStatus, ?string $beforeNote, ErrorReport $report): ?string
    {
        if ($report->status !== $beforeStatus) {
            return match (true) {
                $report->status === 'resolved'                                  => 'resolved',
                $beforeStatus === 'resolved'                                    => 'reopened',
                $report->status === 'in_progress'                               => 'in_progress',
                default                                                         => null,
            };
        }

        return trim((string) $report->action_taken) !== trim((string) $beforeNote) && filled($report->action_taken) ? 'note' : null;
    }

    /** @param bool $withTriage managers only: the AI analysis (root cause, files, fixes) must never reach the reporter */
    public function mapReport(ErrorReport $r, bool $withTriage = false): array
    {
        $triage = $withTriage ? [
            'classification' => $r->classification,
            'triage'         => $r->triage,
            'triage_status'  => $r->triage_status,
            'triage_error'   => $r->triage_error,
            'plan_md'        => $r->plan_md,
        ] : [];

        return $triage + [
            'id'              => $r->id,
            'report_no'       => $r->report_no,
            'title'           => $r->title,
            'description'     => $r->description,
            'page_url'        => $r->page_url,
            'browser_info'    => $r->browser_info,
            'has_screenshot'  => (bool) $r->screenshot_path,
            'screenshot_url'  => $r->screenshot_path ? route('error-reports.screenshot', $r->id) : null,
            'status'          => $r->status,
            'priority'        => $r->priority,
            'assigned_to'     => $r->assigned_to,
            'assignee_name'   => $r->assignee?->name,
            'action_taken'    => $r->action_taken,
            'resolved_at'     => $r->resolved_at?->toIso8601String(),
            'kind'            => $r->kind ?? 'bug',
            'evidence_level'  => $r->evidence_level,
            'resolution'      => $r->resolution,
            'affected_count'  => (int) ($r->affected_count ?? 1),
            'events'          => $r->relationLoaded('events')
                ? $r->events->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'created_at' => $e->created_at?->toIso8601String()])->values()->all()
                : [],
            'created_at'      => $r->created_at->toIso8601String(),
            'reporter'        => $r->reporter ? ['id' => $r->reporter->id, 'name' => $r->reporter->name, 'position' => $r->reporter->position ?? null] : null,
        ];
    }

    /**
     * The MIS team's update of a report (status, priority, assignee, action taken), with the reporter notified when it moves
     * or a note is added. Shared by the review page and Dyna so both behave the same.
     */
    public function applyManagerUpdate(ErrorReport $report, array $data, int $actorId): void
    {
        if (isset($data['status']) && $data['status'] === 'resolved' && $report->status !== 'resolved') {
            $data['resolved_at'] = now();
        }
        if (isset($data['status']) && $data['status'] !== 'resolved') {
            $data['resolved_at'] = null;
        }

        $beforeStatus = $report->status;
        $beforeNote = $report->action_taken;
        // A priority chosen by a person is never overridden by a later automatic analysis.
        if (isset($data['priority']) && $data['priority'] !== $report->priority) {
            $this->recordEvent($report, 'priority_set', $data['priority'], $actorId);
        }

        $report->update($data);

        // Tell the reporter, in-app and by email, when it moves (in progress / resolved / reopened) or MIS adds a note.
        $event = $this->reporterEvent($beforeStatus, $beforeNote, $report);
        if ($event) {
            $this->recordEvent($report, $event, $event === 'note' ? $report->action_taken : null, $actorId);
            $this->notifyReporter($report, $event);
            if ($event === 'resolved') {
                $report->forceFill(['reporter_notified_at' => now()])->save();
                $this->notifySubscribers($report);
            }
        }
    }
}
