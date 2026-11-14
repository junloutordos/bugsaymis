<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ImpersonationSession;
use App\Models\Student;
use App\Models\StudentAuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\JsonResponse;
use App\Services\AuditLogPresenter;
use App\Services\Impersonation\SessionPresenter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImpersonationController extends Controller
{
    public function __construct(private ImpersonationService $impersonation) {}

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $this->impersonation->start($request->user(), User::findOrFail($data['user_id']), $data['reason'], $request);

        return response()->json(['redirect' => route('dashboard')]);
    }

    private const PER_PAGE = [10, 15, 25, 50, 100];

    public function index(Request $request, SessionPresenter $presenter)
    {
        $filters = $this->filters($request);
        $perPage = in_array((int) $request->query('per_page'), self::PER_PAGE, true) ? (int) $request->query('per_page') : 25;
        $page = $this->query($filters)->with('admin:id,name')->paginate($perPage)->withQueryString();

        return Inertia::render('Impersonation/Index', [
            'sessions' => $presenter->presentMany(collect($page->items())),
            'pagination' => [
                'from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total(),
                'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(),
                'current' => $page->currentPage(), 'last' => $page->lastPage(),
            ],
            'filters' => $filters + ['per_page' => $perPage],
            'stats' => $this->stats(),
            'options' => [
                'admins' => User::whereIn('id', ImpersonationSession::query()->distinct()->pluck('admin_id'))->orderBy('name')->get(['id', 'name']),
                'outcomes' => collect(['live' => 'Live now', 'timed_out' => 'Timed out'])
                    ->merge(SessionPresenter::OUTCOMES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            ],
        ]);
    }

    /** Everything one session did, oldest first, for the drawer. */
    public function show(ImpersonationSession $session, SessionPresenter $presenter, AuditLogPresenter $audit): JsonResponse
    {
        $rows = AuditLog::with(['user', 'impersonator'])->where('impersonation_session_id', $session->id)->orderBy('created_at')->orderBy('id')->get();
        $events = collect($audit->presentMany($rows))->map(fn (array $e) => [
            'key' => 'a'.$e['id'], 'at' => $e['when_iso'], 'time' => explode(' · ', $e['when'])[1] ?? $e['when'],
            'what' => $e['what'], 'actor' => $e['actor'], 'color' => $e['color'], 'category' => $e['category_label'],
            'changes' => array_slice($e['changes'], 0, 3), 'target' => $e['target']['name'] ?? null,
        ]);

        if ($session->kind === 'student') {
            $events = $events->concat(StudentAuditLog::where('impersonation_session_id', $session->id)->orderBy('created_at')->orderBy('id')->get()->map(function (StudentAuditLog $l) {
                $at = $l->created_at->copy()->timezone(config('app.timezone'));
                $phrase = \App\Http\Controllers\Reports\StudentAuditLogController::PHRASES[$l->action] ?? str_replace(['.', '_', '-'], ' ', $l->action);

                return [
                    'key' => 's'.$l->id, 'at' => $at->toIso8601String(), 'time' => $at->format('g:i A'), 'what' => ucfirst($phrase),
                    'actor' => $l->actor_name ?: 'The student', 'color' => $l->outcome === 'failed' ? 'red' : 'blue',
                    'category' => $l->outcome === 'success' ? 'Student Portal' : ucfirst($l->outcome), 'changes' => [], 'target' => null,
                ];
            }));
        }

        return response()->json([
            'session' => $presenter->present($session->load('admin:id,name')),
            'events' => $events->sortBy('at')->values(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $sessions = $this->query($this->filters($request))->with('admin:id,name')->limit(5000)->get();
        $presenter = app(SessionPresenter::class);

        return response()->streamDownload(function () use ($sessions, $presenter) {
            $out = fopen('php://output', 'w');
            fwrite($out, "ï»¿");
            fputcsv($out, ['Started', 'Ended', 'Length', 'Viewed as', 'Type', 'Roles', 'Started by', 'Reason', 'How it ended', 'Changes', 'Rehearsals', 'Blocked', 'Emails held back', 'IP address']);
            foreach ($sessions as $s) {
                $r = $presenter->present($s);
                fputcsv($out, [$r['when'], $r['ended_at'], $r['length'], $r['target'], $r['kind'] === 'student' ? 'Student' : 'Employee',
                    implode(', ', $r['roles']), $r['admin'], $r['reason'], $r['outcome'], $r['actions'], $r['rehearsals'], $r['blocked'], $r['mail_held'], $r['ip']]);
            }
            fclose($out);
        }, 'view-as-sessions-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string,mixed> */
    private function filters(Request $request): array
    {
        $date = function ($v) {
            try {
                return $v ? Carbon::parse((string) $v)->format('Y-m-d') : null;
            } catch (\Throwable) {
                return null;
            }
        };

        return [
            'q' => trim((string) $request->query('q', '')),
            'kind' => in_array($request->query('kind'), ['employee', 'student'], true) ? $request->query('kind') : '',
            'admin_id' => $request->filled('admin_id') ? (int) $request->query('admin_id') : null,
            'end_reason' => in_array($request->query('end_reason'), ['live', 'timed_out', ...array_keys(SessionPresenter::OUTCOMES)], true) ? $request->query('end_reason') : '',
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
        ];
    }

    /** @param array<string,mixed> $f */
    private function query(array $f): Builder
    {
        $query = ImpersonationSession::query()->orderByDesc('started_at')->orderByDesc('id');

        if ($f['q'] !== '') {
            $query->where(fn ($w) => $w->where('target_name', 'like', "%{$f['q']}%")->orWhere('reason', 'like', "%{$f['q']}%"));
        }
        if ($f['kind']) {
            $query->where('kind', $f['kind']);
        }
        if ($f['admin_id']) {
            $query->where('admin_id', $f['admin_id']);
        }
        match ($f['end_reason']) {
            'live' => $query->whereNull('ended_at')->where('expires_at', '>', now()),
            'timed_out' => $query->whereNull('ended_at')->where('expires_at', '<=', now()),
            '' => null,
            default => $query->where('end_reason', $f['end_reason']),
        };
        if ($f['from']) {
            $query->where('started_at', '>=', Carbon::parse($f['from'], config('app.timezone'))->startOfDay());
        }
        if ($f['to']) {
            $query->where('started_at', '<=', Carbon::parse($f['to'], config('app.timezone'))->endOfDay());
        }

        return $query;
    }

    /** @return array<string,int> */
    private function stats(): array
    {
        $month = ImpersonationSession::query()->where('started_at', '>=', now()->startOfMonth());

        return [
            'sessions' => (clone $month)->count(),
            'people' => (int) (clone $month)->select(DB::raw("COUNT(DISTINCT CONCAT(kind, ':', target_id)) as n"))->value('n'),
            'rehearsals' => (int) (clone $month)->sum('rehearsals_count'),
            'blocked' => (int) (clone $month)->sum('blocked_count'),
        ];
    }

    public function startStudent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $this->impersonation->startStudent($request->user(), Student::findOrFail($data['student_id']), $data['reason'], $request);

        return response()->json(['redirect' => route('student-portal.dashboard')]);
    }

    public function leave(Request $request): JsonResponse
    {
        $student = $this->impersonation->isImpersonatingStudent($request);
        $this->impersonation->leave($request);

        return response()->json(['redirect' => route('impersonate.index')]);
    }

    /** Dev only: sign for real while viewing as an employee (the dev database is a prod snapshot). */
    public function commitMode(Request $request): JsonResponse
    {
        $this->assertDevRealCommit($request);
        $enabled = $request->boolean('enabled');

        $request->session()->put('impersonation_commit_real', $enabled);
        AuditLogger::log([
            'action' => 'impersonation.commit_mode',
            'new_values' => ['enabled' => $enabled],
        ]);

        return response()->json(['enabled' => $enabled]);
    }

    /** Dev only: set the viewed employee's signature PIN on the dev copy so a real signature can be tested. */
    public function devResetPin(Request $request, DigitalSignatureService $signatures): JsonResponse
    {
        $this->assertDevRealCommit($request);
        $data = $request->validate(['pin' => ['required', 'digits:6']]);

        $signatures->setPin($request->user(), $data['pin']);
        AuditLogger::log(['action' => 'impersonation.pin_reset', 'auditable_type' => User::class, 'auditable_id' => $request->user()->id]);

        return response()->json(['ok' => true]);
    }

    private function assertDevRealCommit(Request $request): void
    {
        abort_unless(config('impersonation.allow_real_commit') && ! app()->isProduction(), 404);
        abort_unless($this->impersonation->isImpersonatingEmployee($request), 403, 'Start a "view as" session first.');
    }

    public function candidates(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $role = trim((string) $request->query('role', ''));

        $users = $this->eligibleEmployees()
            ->with('roles:id,name')
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q) {
                $w->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%");
            }))
            ->when($role !== '', fn ($query) => $query->whereHas('roles', fn ($r) => $r->where('name', $role)))
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'position']);

        $students = mb_strlen($q) >= 2 && $role === ''
            ? $this->activeStudents()
                ->where(fn ($w) => $w->where('lastname', 'like', "%{$q}%")->orWhere('firstname', 'like', "%{$q}%")
                    ->orWhere('pisaysystemID', 'like', "%{$q}%")->orWhereRaw("CONCAT(lastname, ' ', firstname) like ?", ["%{$q}%"]))
                ->orderBy('lastname')->limit(10)->get()
            : collect();

        // With nothing typed, also offer the last few people this admin viewed as.
        $recent = [];
        if ($q === '' && $role === '') {
            $ids = (array) $request->session()->get(ImpersonationService::KEY_RECENT, []);
            $byId = $this->eligibleEmployees()->with('roles:id,name')->whereIn('id', $ids)->get(['id', 'name', 'position'])->keyBy('id');
            $recent = collect($ids)->map(fn ($id) => $byId->get($id))->filter()->map(fn (User $u) => $this->present($u))->values();
        }

        return response()->json([
            'data' => $users->map(fn (User $u) => $this->present($u))->concat($students->map(fn ($s) => $this->presentStudent($s)))->values(),
            'recent' => $recent,
        ]);
    }

    public function rolePreview(Request $request, string $role): JsonResponse
    {
        if (strcasecmp($role, 'Student') === 0) {
            $student = $this->activeStudents()->orderBy('lastname')->first();
            abort_unless($student, 404, 'No active student found.');

            return response()->json(['data' => $this->presentStudent($student)]);
        }

        $user = $this->eligibleEmployees()
            ->with('roles:id,name')
            ->whereHas('roles', fn ($r) => $r->where('name', $role))
            ->orderBy('name')
            ->first(['id', 'name', 'position']);

        abort_unless($user, 404, 'No active employee holds that role.');

        return response()->json(['data' => $this->present($user)]);
    }

    /** Active, non-Administrator employee accounts — the only valid targets. */
    private function eligibleEmployees()
    {
        return User::employees()
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
            ->whereDoesntHave('roles', fn ($r) => $r->where('name', 'Administrator'));
    }

    private function activeStudents()
    {
        return Student::query()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'Withdrawn'));
    }

    private function presentStudent(Student $s): array
    {
        return [
            'id' => $s->id,
            'name' => trim("{$s->lastname}, {$s->firstname}"),
            'position' => $s->pisaysystemID,
            'roles' => ['Student'],
            'kind' => 'student',
        ];
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'position' => $u->position,
            'roles' => $u->roles->pluck('name')->values(),
            'kind' => 'employee',
        ];
    }
}
