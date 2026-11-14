<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        return response()->json(['redirect' => route($student ? 'students.index' : 'users.index')]);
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
