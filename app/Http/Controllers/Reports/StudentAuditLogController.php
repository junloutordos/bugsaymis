<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\StudentAuditLog;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Admin-only viewer for the Student Portal / AtlasGo audit trail. Read-only: nothing here edits or deletes a row. */
class StudentAuditLogController extends Controller
{
    private const PER_PAGE = [25, 50, 100];

    private const PHRASES = [
        'auth.login' => 'signed in',
        'auth.google_login' => 'signed in with Google',
        'auth.google_link' => 'linked a Google account to a student record',
        'auth.link' => 'linked a Google account to a student record',
        'auth.logout' => 'signed out',
        'auth.register' => 'registered an account',
        'auth.verify_email' => 'verified an email address',
        'auth.resend_verification' => 'asked for a new verification code',
        'logout' => 'signed out',
        'students.link' => 'linked a child to their account',
        'students.unlink' => 'removed a linked child',
        'link-requests.store' => 'asked to link a child by email',
        'link-requests.destroy' => 'cancelled a child link request',
        'profile.save' => 'saved a section of their profile',
        'medical.save' => 'saved a section of their medical record',
        'student.portal.profile.save' => 'saved a section of their profile',
        'student.portal.medical.save' => 'saved a section of their medical record',
        'rh-application.store' => 'submitted a residence hall application',
        'student.portal.rh-application.store' => 'submitted a residence hall application',
        'rh-leave-passes.store' => 'filed a residence hall leave pass',
        'student.portal.leave-passes.store' => 'filed a residence hall leave pass',
        'admission-slips.store' => 'requested a class admission slip',
        'student.portal.admission-slips.requests.store' => 'requested a class admission slip',
        'admission-slips.destroy' => 'cancelled an admission slip request',
        'student.portal.admission-slips.requests.destroy' => 'cancelled an admission slip request',
        'lost-found.store' => 'reported a lost or found item',
        'student.portal.lost-found.store' => 'reported a lost or found item',
        'sos.trigger' => 'triggered an SOS alert',
        'student.portal.sos.trigger' => 'triggered an SOS alert',
        'student.portal.sos.end' => 'ended an SOS alert',
        'student.portal.profile-update.store' => 'asked for a change to their student record',
        'teacher-evaluations.accept' => 'accepted the teacher evaluation briefing',
        'teacher-evaluations.submit' => 'submitted a teacher evaluation',
        'praise-surveys.submit' => 'submitted a PRAISE survey',
        'learn.assignments.submit' => 'submitted an assignment',
        'learn.quiz-attempts.start' => 'started a quiz',
        'learn.quiz-attempts.submit' => 'submitted a quiz',
        'learn.discussion-posts.store' => 'posted in a discussion',
        'learn.discussion-posts.update' => 'edited a discussion post',
        'learn.discussion-posts.destroy' => 'deleted a discussion post',
        'notification-preferences.update' => 'changed their notification settings',
        'profile' => 'viewed their profile', 'medical' => 'viewed their medical record',
        'rh-application.show' => 'viewed the residence hall application',
        'admission-slips.document' => 'opened an admission slip request document',
        'admission-slips.pdf' => 'downloaded an admission slip',
        'learn.submissions.file' => 'opened a submitted file',
        'learn.quiz-attempts.show' => 'reviewed a quiz attempt',
        'lost-found.photo' => 'viewed a lost and found photo',
        'students.index' => 'viewed their linked children',
        'students.find' => 'looked up a student by ID',
        'students.grades' => 'viewed grades',
        'students.schedule' => 'viewed a class schedule',
        'attendance.index' => 'viewed the attendance log',
        'attendance.today' => "viewed today's attendance",
        'student.profile' => 'viewed their profile', 'student.photo' => 'viewed their photo', 'student.id-card' => 'viewed their ID card',
        'student.grades' => 'viewed their grades', 'student.schedule' => 'viewed their class schedule', 'student.attendance' => 'viewed their attendance',
        'student.portal.profile' => 'viewed their profile', 'student.portal.medical' => 'viewed their medical record',
        'student.portal.clearance.pdf' => 'downloaded their clearance',
        'student.portal.admission-slips.requests.document' => 'opened an admission slip request document',
        'student.portal.admission-slips.pdf' => 'downloaded an admission slip',
        'student.portal.lost-found.photo' => 'viewed a lost and found photo',
    ];

    public function __construct()
    {
        $this->middleware('role:Administrator');
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $query = $this->query($filters);

        if ($request->query('export') === 'csv') {
            AuditLogger::log(['action' => 'report.exported', 'new_values' => ['report' => 'Student & Parent Audit Logs', 'format' => 'csv']]);

            return $this->exportCsv($query);
        }

        $perPage = in_array((int) $request->query('per_page'), self::PER_PAGE, true) ? (int) $request->query('per_page') : 25;
        $page = $query->paginate($perPage)->withQueryString();

        $names = DB::table('students')
            ->whereIn('pisaysystemID', collect($page->items())->pluck('pisaysystem_id')->filter()->unique())
            ->get(['pisaysystemID', 'firstname', 'lastname'])
            ->mapWithKeys(fn ($s) => [$s->pisaysystemID => trim("{$s->lastname}, {$s->firstname}", ', ')]);

        return Inertia::render('Reports/StudentAuditLogs/Index', [
            'entries' => collect($page->items())->map(fn (StudentAuditLog $l) => $this->present($l, $names))->values(),
            'pagination' => [
                'from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total(),
                'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
                'current' => $page->currentPage(), 'last' => $page->lastPage(),
            ],
            'filters' => $filters + ['per_page' => $perPage],
        ]);
    }

    /** @return array<string,mixed> */
    private function filters(Request $request): array
    {
        $in = fn (string $key, array $allowed) => in_array($request->query($key), $allowed, true) ? $request->query($key) : '';

        return [
            'q' => trim((string) $request->query('q', '')),
            'actor_type' => $in('actor_type', ['student', 'parent', 'guest']),
            'channel' => $in('channel', ['portal', 'atlasgo']),
            'category' => $in('category', ['auth', 'write', 'read']),
            'outcome' => $in('outcome', ['success', 'failed', 'denied']),
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'sort' => $request->query('sort') === 'oldest' ? 'oldest' : 'newest',
        ];
    }

    private function date(mixed $value): ?string
    {
        try {
            return $value ? Carbon::parse((string) $value)->format('Y-m-d') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $f */
    private function query(array $f): Builder
    {
        $dir = $f['sort'] === 'oldest' ? 'asc' : 'desc';
        $query = StudentAuditLog::query()->with('impersonator:id,name')->orderBy('created_at', $dir)->orderBy('id', $dir);

        foreach (['actor_type', 'channel', 'category', 'outcome'] as $col) {
            if ($f[$col]) {
                $query->where($col, $f[$col]);
            }
        }
        if ($f['from']) {
            $query->where('created_at', '>=', Carbon::parse($f['from'], config('app.timezone'))->startOfDay());
        }
        if ($f['to']) {
            $query->where('created_at', '<=', Carbon::parse($f['to'], config('app.timezone'))->endOfDay());
        }
        if ($f['q'] !== '') {
            $q = $f['q'];
            $query->where(fn ($w) => $w->where('actor_name', 'like', "%{$q}%")
                ->orWhere('actor_email', 'like', "%{$q}%")
                ->orWhere('pisaysystem_id', 'like', "%{$q}%")
                ->orWhere('action', 'like', "%{$q}%")
                ->orWhere('ip_address', 'like', "%{$q}%"));
        }

        return $query;
    }

    /** @return array<string,mixed> */
    private function present(StudentAuditLog $l, $names): array
    {
        $when = $l->created_at->timezone(config('app.timezone'));
        $actor = $l->actor_name ?: ($l->actor_email ?: 'Someone not signed in');
        $subject = $l->pisaysystem_id ? ($names[$l->pisaysystem_id] ?? null) : null;

        return [
            'id' => $l->id,
            'day' => $when->locale('en_PH')->isoFormat('dddd, MMMM D, YYYY'),
            'when' => $when->format('M j, Y · g:i:s A'),
            'actor' => $actor,
            'actor_type' => $l->actor_type,
            'impersonator' => $l->impersonator?->name,
            'channel' => $l->channel === 'atlasgo' ? 'AtlasGo' : 'Student Portal',
            'what' => self::PHRASES[$l->action] ?? str_replace(['.', '_', '-'], ' ', $l->action),
            'category' => $l->category,
            'outcome' => $l->outcome,
            'subject' => $l->pisaysystem_id ? trim(($subject ? "{$subject} " : '')."({$l->pisaysystem_id})") : null,
            'details' => $l->new_values,
            'technical' => [
                'code' => $l->action, 'method' => $l->http_method, 'status' => $l->status_code,
                'record' => $l->auditable_type ? $l->auditable_type.($l->auditable_id ? " #{$l->auditable_id}" : '') : null,
                'ip' => $l->ip_address, 'device' => $l->user_agent, 'page' => $l->url, 'app_version' => $l->app_version,
            ],
        ];
    }

    /** Stops spreadsheet apps from running a cell that starts like a formula (names, emails and user agents are user-supplied). */
    private function safeCell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function exportCsv(Builder $query): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['When', 'Who', 'Type', 'Channel', 'Action', 'Outcome', 'Student', 'Record', 'Details', 'IP address', 'Device']);
            foreach ($query->cursor() as $l) {
                fputcsv($out, array_map($this->safeCell(...), [
                    $l->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    $l->actor_name ?: $l->actor_email, $l->actor_type, $l->channel,
                    self::PHRASES[$l->action] ?? $l->action, $l->outcome, $l->pisaysystem_id,
                    $l->auditable_type ? $l->auditable_type.' #'.$l->auditable_id : '',
                    $l->new_values ? json_encode($l->new_values, JSON_UNESCAPED_UNICODE) : '',
                    $l->ip_address, $l->user_agent,
                ]));
            }
            fclose($out);
        }, 'student-audit-logs-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
