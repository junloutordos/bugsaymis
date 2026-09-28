<?php

namespace App\Services\Registrar;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\StudentCredential;
use App\Models\User;
use App\Services\Atlas\WorkspaceProvisioningService;
use App\Services\ClassRecord\ClassRecordRosterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WithdrawStudentService
{
    private const REASON_LABELS = [
        'transferred' => 'Transferred to another school',
        'illness' => 'Illness or health reasons',
        'financial' => 'Financial difficulty',
        'distance' => 'Distance from school',
        'family_relocated' => 'Family relocated',
        'death' => 'Death',
        'other' => 'Other',
    ];

    public function __construct(
        private readonly ClassRecordRosterService $classRecordRoster,
        private readonly WorkspaceProvisioningService $workspace,
    ) {}

    public function withdraw(int $studentId, array $data, User $actor): void
    {
        $currentSY = SchoolYear::where('is_current', true)->first();

        $enrollment = StudentEnrollment::where('student_id', $studentId)
            ->when($currentSY, fn ($q) => $q->where('school_year_id', $currentSY->id))
            ->first();

        if (! $enrollment || $enrollment->status !== 'enrolled' || ! $enrollment->section_id) {
            throw ValidationException::withMessages([
                'student' => ['This student has no active, sectioned enrollment for the current school year to withdraw from.'],
            ]);
        }

        $reasonLabel = self::REASON_LABELS[$data['reason']] ?? $data['reason'];
        $auditLine = "Withdrawn — effective {$data['effective_date']}. Marked by {$actor->name} on "
            . now()->format('Y-m-d') . ". Reason: {$reasonLabel}"
            . (($data['reason_detail'] ?? null) ? " — {$data['reason_detail']}" : '');

        DB::transaction(function () use ($enrollment, $auditLine, $studentId, $data, $currentSY) {
            $enrollment->status = 'withdrawn';
            $enrollment->notes = trim(($enrollment->notes ? $enrollment->notes . "\n" : '') . $auditLine);
            $enrollment->save();

            DB::table('students')->where('id', $studentId)->update(['status' => 'Withdrawn']);

            if ($data['deactivate_class_records'] ?? false) {
                $this->classRecordRoster->deactivateForStudent($studentId, $currentSY->id);
            }

            if ($data['revoke_portal_access'] ?? false) {
                StudentCredential::where('student_id', $studentId)->update(['status' => 'inactive']);
                Student::find($studentId)?->tokens()->delete();
            }
        });

        if ($data['suspend_workspace'] ?? false) {
            $this->workspace->suspendStudent($studentId);
        }
    }
}
