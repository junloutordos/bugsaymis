<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Support\Facades\DB;

class AdmissionSlipRequestService
{
    public const REGISTRAR_PERMISSION = 'homeroom-attendance.admission-slip.issue';

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipDocumentStore $documents,
        private RosterService $roster,
        private StudentPushService $push,
    ) {
    }

    /** @param array<int,string> $itemKeys keys from AdmissionSlipService::pendingForStudent */
    public function submit(int $studentId, array $itemKeys, string $reason, ?string $attachmentType, ?string $documentBase64): AdmissionSlipRequest
    {
        $itemKeys = array_values(array_unique($itemKeys));
        abort_if($itemKeys === [], 422, 'Select at least one attendance item.');

        $enrollment = $this->slips->currentEnrollment($studentId);
        abort_if(! $enrollment, 422, 'You are not enrolled in the current school year.');

        $available = $this->slips->pendingForStudent($studentId)->keyBy('item_key');
        $items = [];
        foreach ($itemKeys as $key) {
            $item = $available->get($key);
            abort_if(! $item, 422, 'One or more selected items no longer need a slip.');
            abort_if($item['request_status'] === 'pending', 422, 'One or more selected items already have a pending request.');
            $items[] = [
                'type' => $item['type'],
                'reference_id' => $item['reference_id'],
                'date' => $item['date'],
                'infraction_type' => $item['infraction_type'],
            ];
        }

        // Validate + store the document only after every cheap check passed (no orphaned S3 objects on a 422).
        $path = $documentBase64 ? $this->documents->store($documentBase64, $studentId) : null;

        $request = AdmissionSlipRequest::create([
            'student_id' => $studentId,
            'section_id' => $enrollment->section_id,
            'school_year_id' => $enrollment->school_year_id,
            'items' => $items,
            'reason' => $reason,
            'attachment_type' => $attachmentType,
            'supporting_document_path' => $path,
            'status' => 'pending',
        ]);

        $this->notifyRegistrars($request);

        return $request;
    }

    public function cancel(AdmissionSlipRequest $request, int $studentId): void
    {
        abort_unless($request->student_id === $studentId, 404);
        abort_unless($request->status === 'pending', 422, 'Only pending requests can be cancelled.');

        $request->update(['status' => 'cancelled']);
    }

    public function approve(
        AdmissionSlipRequest $request,
        int $reviewerId,
        string $excusedStatus,
        ?int $offenseCount = null,
        ?string $attachmentType = null,
        ?string $note = null,
    ): AdmissionSlipRequest {
        abort_unless($request->status === 'pending', 422, 'This request has already been reviewed.');

        $groups = collect($request->items)->groupBy(fn ($i) => $i['infraction_type'].'|'.$i['date']);
        abort_if($offenseCount !== null && $groups->count() > 1, 422, 'A count can only be set when the request covers a single incident.');

        // Every item must still be unresolved BEFORE issuing anything — issue() sends notifications.
        $stillPending = $this->slips->pendingForStudent($request->student_id)->pluck('item_key')->all();
        foreach ($request->items as $item) {
            abort_if(! in_array($item['type'].':'.$item['reference_id'], $stillPending, true), 422,
                'One or more items were already resolved. Review the student\'s list and reject or recreate the request.');
        }

        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        DB::transaction(function () use ($request, $groups, $reviewerId, $excusedStatus, $offenseCount, $attachmentType, $note, $term) {
            $ids = [];
            foreach ($groups as $items) {
                $first = $items->first();
                $slip = $this->slips->issue([
                    'student_id' => $request->student_id,
                    'section_id' => $request->section_id,
                    'infraction_date' => $first['date'],
                    'infraction_type' => $first['infraction_type'],
                    'excused_status' => $excusedStatus,
                    'reason' => $request->reason,
                    'offense_count' => $offenseCount ?? $this->defaultOffenseCount($first['infraction_type'], $items->count()),
                    'attachment_type' => $attachmentType ?? $request->attachment_type,
                    'supporting_document_path' => $request->supporting_document_path,
                ], $reviewerId, $term->id);
                $ids[] = $slip->id;
            }

            $request->update([
                'status' => 'approved',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'decision_note' => $note,
                'admission_slip_ids' => $ids,
            ]);
        });

        $this->push->send(
            $request->student_id,
            'Class Admission Slip approved',
            'Your request was approved ('.ucfirst($excusedStatus).').'.($note ? " {$note}" : ''),
            ['type' => 'admission_slip_decision', 'request_id' => $request->id],
        );

        return $request->fresh();
    }

    public function reject(AdmissionSlipRequest $request, int $reviewerId, string $note): AdmissionSlipRequest
    {
        abort_unless($request->status === 'pending', 422, 'This request has already been reviewed.');
        abort_if(trim($note) === '', 422, 'A reason for rejecting is required.');

        $request->update([
            'status' => 'rejected',
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
            'decision_note' => trim($note),
        ]);

        $this->push->send(
            $request->student_id,
            'Class Admission Slip request not approved',
            trim($note),
            ['type' => 'admission_slip_decision', 'request_id' => $request->id],
        );

        return $request->fresh();
    }

    private function defaultOffenseCount(string $infractionType, int $itemsInGroup): ?int
    {
        return match ($infractionType) {
            'absence' => 1,
            'tardy' => null,
            default => $itemsInGroup, // cut_class / cutting_suspected
        };
    }

    private function notifyRegistrars(AdmissionSlipRequest $request): void
    {
        $student = Student::find($request->student_id);
        $name = $student ? trim("{$student->lastname}, {$student->firstname}") : 'A student';
        $count = count($request->items);

        $registrars = User::where('status', '<>', 'inactive')
            ->whereIn('id', fn ($q) => $q->select('role_user.user_id')->from('role_user')
                ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permissions.name', self::REGISTRAR_PERMISSION))
            ->get();

        foreach ($registrars as $user) {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip Request',
                referenceNo: 'Request #'.$request->id,
                newStatus: 'Pending',
                url: route('homeroom-attendance.admission-slips.index', ['section' => $request->section_id]),
                remarks: "{$name} — {$count} item(s)",
            );
        }
    }
}
