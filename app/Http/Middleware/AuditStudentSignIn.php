<?php

namespace App\Http\Middleware;

use App\Services\StudentAuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audit trail for the public AtlasGo auth routes (password / Google sign-in,
 * register, email verification). The body is read from the response, so the
 * controllers stay untouched. Passwords and tokens are never recorded.
 */
class AuditStudentSignIn
{
    private const ACTIONS = [
        'mobile.login' => 'auth.login',
        'mobile.student.google-login' => 'auth.google_login',
        'mobile.student.google-link' => 'auth.google_link',
        'mobile.register' => 'auth.register',
        'mobile.student.register' => 'auth.register',
        'mobile.verify-email' => 'auth.verify_email',
        'mobile.resend-verification' => 'auth.resend_verification',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->record($request, $response);
        } catch (\Throwable $e) {
            \Log::warning('AuditStudentSignIn failed: '.$e->getMessage());
        }

        return $response;
    }

    private function record(Request $request, Response $response): void
    {
        $action = self::ACTIONS[$request->route()?->getName()] ?? null;
        if (! $action) {
            return;
        }

        $body = json_decode((string) $response->getContent(), true);
        $body = is_array($body) ? $body : [];
        $status = $response->getStatusCode();
        $ok = $status < 400;
        $user = $body['user'] ?? [];
        $role = $body['role'] ?? null;
        $email = $user['email'] ?? $body['email'] ?? $request->input('email');

        $data = [
            'category' => 'auth',
            'action' => $action,
            'outcome' => $ok ? 'success' : 'failed',
            'status_code' => $status,
            'actor_type' => in_array($role, ['student', 'parent'], true) ? $role : 'guest',
            'actor_id' => $user['id'] ?? null,
            'actor_name' => $user['name'] ?? null,
            'actor_email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 255) : null,
            'new_values' => array_filter([
                'device' => $request->input('device_name'),
                'platform' => $request->input('platform'),
                'reason' => $ok ? null : mb_substr((string) ($body['message'] ?? collect($body['errors'] ?? [])->flatten()->first() ?? ''), 0, 200),
                'needs_link' => $body['needs_link'] ?? null,
            ]) ?: null,
        ];

        if ($role === 'student' && isset($body['student_id'])) {
            $data['pisaysystem_id'] = \DB::table('students')->where('id', $body['student_id'])->value('pisaysystemID');
        }

        StudentAuditLogger::log($data, $request);
    }
}
