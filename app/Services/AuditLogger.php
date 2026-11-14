<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class AuditLogger
{
    public static function log(array $data): AuditLog
    {
        $payload = array_merge([
            // Students and parents (Sanctum) share id space with users; only employees may be attributed.
            'user_id' => Auth::user() instanceof \App\Models\User ? Auth::id() : null,
            'impersonator_id' => app(\App\Services\Impersonation\ImpersonationService::class)->currentImpersonatorId(),
            'impersonation_session_id' => app(\App\Services\Impersonation\ImpersonationService::class)->currentSessionId(),
            'ip_address' => Request::ip(),
            'user_agent' => Request::header('User-Agent'),
            'url' => self::requestUrl(),
        ], $data);

        return AuditLog::create($payload);
    }

    /**
     * The audit_logs.url column is a 255-char string, so an over-long URL
     * makes the insert throw and 500s whatever request was being audited
     * (a login, in the OAuth callback case). The Google OAuth callback also
     * carries a single-use code/state in its query string, which has no
     * business in an audit trail — log only its path.
     */
    private static function requestUrl(): string
    {
        $url = Request::is('auth/google/callback') ? Request::url() : Request::fullUrl();

        return mb_substr($url, 0, 255);
    }

    public static function logModelEvent($model, string $action)
    {
        try {
            $old = null;
            $new = null;

            // Normalize action names to the simplified set requested by the user
            $normalized = null;
            if ($action === 'created') {
                $normalized = 'add';
                $new = $model->getAttributes();
            } elseif ($action === 'updated') {
                $changes = $model->getChanges();

                // Detect status transitions to map to approve/decline
                if (array_key_exists('status', $changes)) {
                    $status = strtolower((string) $changes['status']);
                    if (str_contains($status, 'approve')) {
                        $normalized = 'approve';
                    } elseif (str_contains($status, 'decline')) {
                        $normalized = 'decline';
                    }
                }

                // default to edit if no special mapping
                if (! $normalized) $normalized = 'edit';

                $oldVals = [];
                foreach ($changes as $k => $v) {
                    $oldVals[$k] = $model->getOriginal($k);
                }
                $old = $oldVals;
                $new = $changes;
            } elseif ($action === 'deleted') {
                $normalized = 'delete';
                $old = $model->getAttributes();
            }

            return self::log([
                'action' => $normalized ?? $action,
                'auditable_type' => get_class($model),
                'auditable_id' => $model->getKey(),
                'old_values' => $old,
                'new_values' => $new,
            ]);
        } catch (\Throwable $e) {
            // swallow to avoid breaking app flow; developers can inspect logs
            \Log::warning('AuditLogger failed: '.$e->getMessage());
        }

        return null;
    }
}
