<?php

namespace App\Services;

use App\Mail\ErrorReportSubmittedMail;
use App\Models\ErrorReport;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class ErrorReportService
{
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
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(fn ($q) =>
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('report_no', 'like', "%{$search}%")
                  ->orWhereHas('reporter', fn ($u) => $u->where('name', 'like', "%{$search}%"))
            );
        }
        if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
            $query->whereBetween('created_at', [
                \Carbon\Carbon::parse($filters['date_from'])->startOfDay(),
                \Carbon\Carbon::parse($filters['date_to'])->endOfDay(),
            ]);
        }

        return $query;
    }

    public function misList(array $columns = ['id', 'name']): \Illuminate\Support\Collection
    {
        return User::havingPermission('error-reports.manage')->get($columns);
    }

    // ── Report lifecycle helpers ──────────────────────────────────────────────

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
        $misUsers = $this->misList(['id', 'name', 'email']);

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
                    route('error-reports.index'),
                );
            } catch (\Throwable $e) {
                logger()->error('Failed to send error report notification', ['mis_id' => $mis->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function mapReport(ErrorReport $r): array
    {
        return [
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
            'created_at'      => $r->created_at->toIso8601String(),
            'reporter'        => $r->reporter ? ['id' => $r->reporter->id, 'name' => $r->reporter->name, 'position' => $r->reporter->position ?? null] : null,
        ];
    }
}
