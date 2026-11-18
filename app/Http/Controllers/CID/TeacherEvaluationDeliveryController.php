<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Jobs\SendTeacherEvaluationRelease;
use App\Jobs\SendUnitHeadEvaluationRelease;
use App\Models\TeacherEvaluation\Delivery;
use App\Models\TeacherEvaluation\Period;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;

class TeacherEvaluationDeliveryController extends Controller
{
    public function index(Period $period): JsonResponse
    {
        $rows = Delivery::with('recipient:id,name')->where('period_id', $period->id)
            ->orderByRaw("email_status = 'failed' desc")->orderByDesc('id')->get();

        return response()->json(['data' => $rows->map(fn (Delivery $d) => [
            'id' => $d->id,
            'recipient' => $d->recipient?->name,
            'kind' => $d->kind,
            'version' => $d->version,
            'email_status' => $d->email_status,
            'error' => $d->error,
            'sent_at' => $d->sent_at?->toIso8601String(),
        ])->values()]);
    }

    public function resend(Period $period, Delivery $delivery): JsonResponse
    {
        abort_unless($delivery->period_id === $period->id, 404);

        // Mark it queued BEFORE dispatching: a fast or synchronous worker must be able to overwrite it with the outcome.
        $delivery->update(['email_status' => 'queued', 'error' => null]);
        dispatch($delivery->kind === 'unit_head'
            ? new SendUnitHeadEvaluationRelease($period->id, (int) $delivery->recipient_id, $delivery->version)
            : new SendTeacherEvaluationRelease($period->id, (int) $delivery->recipient_id, $delivery->version));

        AuditLogger::log([
            'action' => 'teacher_eval.delivery.resend', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
            'new_values' => ['delivery_id' => $delivery->id, 'recipient_id' => $delivery->recipient_id, 'kind' => $delivery->kind],
        ]);

        return response()->json(['ok' => true]);
    }
}
