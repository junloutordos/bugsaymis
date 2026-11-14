<?php

namespace App\Services;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\StudentAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Writes the Student Portal / AtlasGo audit trail (student_audit_logs).
 * Never throws: a failed audit write must not break the student's request.
 */
class StudentAuditLogger
{
    public const CHANNEL_PORTAL = 'portal';
    public const CHANNEL_ATLASGO = 'atlasgo';

    /** Request fields whose values are never recorded, only their names. */
    private const SECRET_FIELDS = ['password', 'password_confirmation', 'current_password', 'pin', 'token', 'id_token', 'code', 'otp', 'verification_code'];

    /**
     * @param  array<string,mixed>  $data  action, category, channel, outcome, auditable_*, old/new_values, actor_*, pisaysystem_id, status_code
     */
    public static function log(array $data, ?Request $request = null): ?StudentAuditLog
    {
        try {
            $request ??= request();
            $actor = isset($data['actor_type']) ? [] : self::actor($request);

            return StudentAuditLog::create(array_merge([
                'channel' => self::channel($request),
                'category' => 'write',
                'outcome' => 'success',
                'http_method' => $request->method(),
                'impersonator_id' => $request->hasSession() && $request->session()->get('student_impersonated_by')
                    ? (int) $request->session()->get('student_impersonated_by')
                    : null,
                'impersonation_session_id' => $request->hasSession() ? app(\App\Services\Impersonation\ImpersonationService::class)->currentStudentSessionId() : null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'url' => mb_substr($request->path() === '/' ? '/' : '/'.$request->path(), 0, 255),
                'app_version' => mb_substr((string) $request->header('X-App-Version', ''), 0, 20) ?: null,
            ], $actor, $data));
        } catch (\Throwable $e) {
            \Log::warning('StudentAuditLogger failed: '.$e->getMessage());
        }

        return null;
    }

    public static function channel(Request $request): string
    {
        return $request->is('api/*') ? self::CHANNEL_ATLASGO : self::CHANNEL_PORTAL;
    }

    /** @return array<string,mixed> */
    public static function actor(Request $request): array
    {
        $user = $request->user();

        if ($user instanceof Student) {
            return [
                'actor_type' => 'student',
                'actor_id' => $user->id,
                'actor_name' => self::studentName($user),
                'pisaysystem_id' => $user->pisaysystemID,
            ];
        }

        if ($user instanceof ParentContact) {
            return [
                'actor_type' => 'parent',
                'actor_id' => $user->id,
                'actor_name' => $user->name,
                'actor_email' => $user->email,
                'pisaysystem_id' => self::subjectFromRoute($request),
            ];
        }

        if ($pisayId = $request->hasSession() ? $request->session()->get('student_pisaysystemID') : null) {
            return [
                'actor_type' => 'student',
                'actor_id' => DB::table('students')->where('pisaysystemID', $pisayId)->value('id'),
                'actor_name' => $request->session()->get('student_name'),
                'actor_email' => $request->session()->get('student_google_email'),
                'pisaysystem_id' => $pisayId,
            ];
        }

        return ['actor_type' => 'guest'];
    }

    /** The student a parent's request is about, taken from {studentId} / {barcode}. */
    public static function subjectFromRoute(Request $request): ?string
    {
        $route = $request->route();
        if (! $route) {
            return null;
        }
        if ($barcode = $route->parameter('barcode')) {
            return is_scalar($barcode) ? (string) $barcode : null;
        }
        if ($id = $route->parameter('studentId')) {
            return DB::table('students')->where('id', $id)->value('pisaysystemID');
        }

        return null;
    }

    public static function studentName(object $student): string
    {
        return trim(($student->lastname ?? '').', '.($student->firstname ?? ''), ', ');
    }

    /**
     * Field names of a write, never values — profile, medical and residence data
     * of minors stays out of the log; the owning record holds the actual data.
     *
     * @return array<string,mixed>
     */
    public static function describeInput(Request $request): array
    {
        $fields = collect($request->except(['_token', '_method']))
            ->keys()
            ->map(fn ($k) => in_array(strtolower((string) $k), self::SECRET_FIELDS, true) ? $k.' (hidden)' : (string) $k)
            ->values()
            ->all();

        $params = collect($request->route()?->parameters() ?? [])
            ->map(fn ($v) => is_object($v) && method_exists($v, 'getKey') ? $v->getKey() : (is_scalar($v) ? $v : null))
            ->filter(fn ($v) => $v !== null)
            ->all();

        return array_filter(['fields' => $fields, 'params' => $params]);
    }
}
