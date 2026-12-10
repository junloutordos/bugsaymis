<?php

namespace App\Http\Middleware;

use App\Services\StudentAuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audit trail for signed-in Student Portal and AtlasGo requests (student and parent).
 * Logs every write, plus the reads in READS. Records field NAMES, never values.
 */
class AuditStudentActivity
{
    /** GET routes worth a row: personal records, grades, documents and parent look-ups. */
    private const READS = [
        'profile', 'medical', 'rh-application.show', 'admission-slips.document', 'admission-slips.pdf',
        'learn.submissions.file', 'learn.quiz-attempts.show', 'lost-found.photo',
        'students.index', 'students.find', 'students.grades', 'students.schedule',
        'attendance.index', 'attendance.today',
        'student.profile', 'student.photo', 'student.id-card', 'student.grades', 'student.schedule',
        'student.attendance', 'student.portal.profile', 'student.portal.medical',
        'student.portal.clearance.pdf', 'student.portal.admission-slips.requests.document',
        'student.portal.admission-slips.pdf', 'student.portal.lost-found.photo',
    ];

    /** Writes that are autosave or heartbeat noise. */
    private const SKIP = ['fcm-token', 'learn.quiz-attempts.answer', 'teacher-evaluations.draft', 'alp-evaluation.draft', 'notices.acknowledge'];

    /** Writes that change who can sign in or who is linked to whom. */
    private const AUTH = ['logout', 'students.link', 'students.unlink', 'link-requests.store', 'link-requests.destroy'];

    public function handle(Request $request, Closure $next): Response
    {
        // Resolve the actor before the handler runs: logout deletes the token it came from.
        $actor = StudentAuditLogger::actor($request);

        $response = $next($request);

        try {
            $this->record($request, $response, $actor);
        } catch (\Throwable $e) {
            \Log::warning('AuditStudentActivity failed: '.$e->getMessage());
        }

        return $response;
    }

    /** @param array<string,mixed> $actor */
    private function record(Request $request, Response $response, array $actor): void
    {
        $name = $request->route()?->getName();
        if (! $name) {
            return;
        }

        $action = preg_replace('/^(student-portal|mobile)\./', '', $name);
        $isWrite = ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);

        if (in_array($action, self::SKIP, true) || (! $isWrite && ! in_array($action, self::READS, true))) {
            return;
        }

        $new = $isWrite ? StudentAuditLogger::describeInput($request) : array_filter(['params' => StudentAuditLogger::describeInput($request)['params'] ?? null]);
        $target = collect($request->route()->parameters())->first(fn ($v) => is_object($v) || is_numeric($v));

        StudentAuditLogger::log(array_merge($actor, [
            'category' => in_array($action, self::AUTH, true) ? 'auth' : ($isWrite ? 'write' : 'read'),
            'action' => $action,
            'outcome' => $this->outcome($request, $response),
            'status_code' => $response->getStatusCode(),
            'auditable_type' => is_object($target) ? class_basename($target) : null,
            'auditable_id' => is_object($target) && method_exists($target, 'getKey') ? $target->getKey() : (is_numeric($target) ? (int) $target : null),
            'new_values' => $new ?: null,
        ]), $request);
    }

    private function outcome(Request $request, Response $response): string
    {
        $status = $response->getStatusCode();

        if (in_array($status, [401, 403], true)) {
            return 'denied';
        }
        if ($status >= 400) {
            return 'failed';
        }
        // Inertia/web validation failures redirect back with flashed errors.
        if ($status >= 300 && $request->hasSession() && $request->session()->get('errors')?->any()) {
            return 'failed';
        }

        return 'success';
    }
}
