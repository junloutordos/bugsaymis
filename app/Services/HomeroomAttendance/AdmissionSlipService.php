<?php

namespace App\Services\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * School Registrar workflow: a student returning from an absence, tardy, or
 * cut class needs a Class Admission Slip before being let back into class
 * (CIM 7.0 policy 3.7). Issuing the slip records Excused/Unexcused, links
 * back to the originating attendance row(s) so the monthly report picks up
 * the right classification automatically, captures which subjects/teachers
 * and homeroom adviser are concerned (for the printed "SUBJECT/S" and
 * "Noted by" lines), and notifies all of them in-app.
 *
 * Cut Class (CIM 3.6/3.6.2) can only be witnessed by the subject teacher —
 * the student is on campus but skips or leaves that specific class period —
 * so it is asserted directly on the Class Record Attendance grid
 * (status = 'cut_class'). As a secondary safety net, in case a teacher marks
 * a student Absent instead of using that status, cutting is also still
 * detected here by cross-referencing a subject's Absent record against the
 * same date's Homeroom whole-day record (Present/Tardy) for that student.
 * Both signals are surfaced to the Registrar, tagged separately so it's
 * clear which is a direct teacher assertion and which is a system-detected
 * mismatch. See SubjectAttendanceSyncService for how subject/homeroom stay
 * in sync in the first place.
 */
class AdmissionSlipService
{
    public function __construct(
        private AdvisoryScheduleScopeService $advisoryScope,
        private AdmissionSlipSigningService $signing,
    ) {
    }

    /** Infractions still awaiting a slip — whole-day (homeroom), teacher-asserted cut class, and detected mismatch, newest first. */
    public function pending(int $sectionId): Collection
    {
        return $this->collectPending($sectionId, null, null);
    }

    public function currentEnrollment(int $studentId): ?StudentEnrollment
    {
        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy) {
            return null;
        }

        return StudentEnrollment::where('student_id', $studentId)
            ->where('school_year_id', $sy->id)
            ->where('status', 'enrolled')
            ->first();
    }

    /**
     * The same queue scoped to one student. Subject-level rows are matched by
     * the student's own class-record membership, NOT by section, so Science
     * Core / Elective classes (whose class_records.section_id is a synthetic
     * section) are included. Each item carries request_status = 'pending'
     * when an open student request already covers it.
     */
    public function pendingForStudent(int $studentId): Collection
    {
        $enrollment = $this->currentEnrollment($studentId);
        if (! $enrollment) {
            return collect();
        }

        $openKeys = AdmissionSlipRequest::where('student_id', $studentId)->where('status', 'pending')->get()
            ->flatMap(fn ($r) => collect($r->items)->map(fn ($i) => $i['type'].':'.$i['reference_id']))
            ->all();

        return $this->collectPending((int) $enrollment->section_id, $studentId, (int) $enrollment->school_year_id)
            ->map(fn (array $item) => $item + ['request_status' => in_array($item['item_key'], $openKeys, true) ? 'pending' : null])
            ->values();
    }

    private function collectPending(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $homeroom = AttendanceRecord::query()
            ->whereIn('status', AttendanceRecord::INFRACTION_STATUSES)
            ->where('excused_status', 'n_a')
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId))
            ->with(['attendanceDate', 'student'])
            ->get()
            ->map(function (AttendanceRecord $r) {
                $infractionType = $r->status === 'absent' ? 'absence' : $r->status;
                $wholeDayStatus = $infractionType === 'absence' ? 'absent' : 'tardy';
                $date = $r->attendanceDate->date->toDateString();

                return [
                    'item_key' => 'homeroom:'.$r->id,
                    'type' => 'homeroom',
                    'reference_id' => $r->id,
                    'student_id' => $r->student_id,
                    'student_name' => trim("{$r->student->lastname}, {$r->student->firstname} {$r->student->middlename}"),
                    'date' => $date,
                    'infraction_type' => $infractionType,
                    'subjects' => $this->subjectTeacherRows($r->student_id, $date, $wholeDayStatus)
                        ->pluck('subject_name')->unique()->values()->all(),
                ];
            });

        return $homeroom
            ->concat($this->pendingAssertedCutClass($sectionId, $studentId, $schoolYearId))
            ->concat($this->pendingSuspectedCuttingInstances($sectionId, $studentId, $schoolYearId))
            ->concat($this->pendingSubjectOnly($sectionId, $studentId, $schoolYearId))
            ->concat($this->pendingFlag($sectionId, $studentId, $homeroom))
            ->sortByDesc('date')
            ->values();
    }

    /**
     * Flag Ceremony / Flag Retreat absences and tardies not yet resolved. A record the same day's whole-day
     * homeroom absence/tardy slip will cover (AdmissionSlip::wholeDayCoversFlag) is left out — it rides on that
     * slip instead of asking the student for a second one.
     *
     * @param Collection<int, array> $homeroom the whole-day homeroom items already pending
     */
    private function pendingFlag(int $sectionId, ?int $studentId, Collection $homeroom): Collection
    {
        $coveringTypes = $homeroom->groupBy(fn ($h) => $h['student_id'].'|'.$h['date'])
            ->map(fn (Collection $g) => $g->pluck('infraction_type')->all());

        return FlagAttendanceRecord::query()
            ->whereIn('status', ['absent', 'tardy'])
            ->where('excused_status', 'n_a')
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId))
            ->with(['attendanceDate', 'student'])
            ->get()
            ->reject(function (FlagAttendanceRecord $r) use ($coveringTypes) {
                $date = $r->attendanceDate->date->toDateString();

                return collect($coveringTypes->get($r->student_id.'|'.$date, []))
                    ->contains(fn ($type) => AdmissionSlip::wholeDayCoversFlag($type, $r->attendanceDate->event_type));
            })
            ->map(function (FlagAttendanceRecord $r) {
                $event = $r->attendanceDate->event_type;

                return [
                    'item_key' => 'flag:'.$r->id,
                    'type' => 'flag',
                    'reference_id' => $r->id,
                    'student_id' => $r->student_id,
                    'student_name' => trim("{$r->student->lastname}, {$r->student->firstname} {$r->student->middlename}"),
                    'date' => $r->attendanceDate->date->toDateString(),
                    'infraction_type' => AdmissionSlip::flagInfractionFor($event, $r->status),
                    'subjects' => [AdmissionSlip::FLAG_EVENT_LABELS[$event]],
                ];
            })
            ->values();
    }

    /**
     * A Flag record saved AFTER the same day's covering whole-day slip was issued: stamp it with that slip
     * (same Excused/Unexcused), so it neither reappears in the queue nor needs a second slip.
     */
    public function linkFlagToExistingSlip(FlagAttendanceRecord $record, string $date, string $eventType): void
    {
        if (! in_array($record->status, ['absent', 'tardy'], true) || $record->excused_status !== 'n_a') {
            return;
        }

        $types = array_values(array_filter(['absence', 'tardy'], fn ($t) => AdmissionSlip::wholeDayCoversFlag($t, $eventType)));
        $slip = AdmissionSlip::where('student_id', $record->student_id)
            ->where('infraction_date', $date)
            ->whereIn('infraction_type', $types)
            ->latest('id')
            ->first();

        if ($slip) {
            $record->update(['excused_status' => $slip->excused_status, 'admission_slip_id' => $slip->id]);
        }
    }

    /** Subject teacher directly marked Cut Class (CIM 3.6/3.6.2) — not yet resolved. */
    private function pendingAssertedCutClass(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->when(
                $studentId === null,
                fn ($q) => $q->where('cr.section_id', $sectionId),
                fn ($q) => $q->where('crs.student_id', $studentId)->where('cr.school_year_id', $schoolYearId),
            )
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', 'n_a')
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct()
            ->get();

        return $this->mapCuttingRows($rows, 'cut_class');
    }

    /** Subject Absent + Homeroom Present/Tardy on the same date, not yet resolved — a secondary safety net for a teacher who didn't use the Cut Class status directly. */
    private function pendingSuspectedCuttingInstances(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->join('homeroom_attendance_dates as had', function ($join) use ($sectionId) {
                $join->on('had.date', '=', 'cad.date')->where('had.section_id', '=', $sectionId);
            })
            ->join('homeroom_attendance_records as har', function ($join) {
                $join->on('har.homeroom_attendance_date_id', '=', 'had.id')
                    ->on('har.student_id', '=', 'crs.student_id');
            })
            ->when($studentId !== null, fn ($q) => $q->where('crs.student_id', $studentId)->where('cr.school_year_id', $schoolYearId))
            ->where('car.status', 'absent')
            ->where('car.excused_status', 'n_a')
            ->whereIn('har.status', ['present', 'tardy'])
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct();

        $rows = AttendanceCutExemption::excludeFrom($rows)->get();

        return $this->mapCuttingRows($rows, 'cutting_suspected');
    }

    /**
     * Subject-teacher Absent/Tardy with NO homeroom record for that student
     * and date (adviser never took homeroom, or the student has no row) —
     * the other three sources all need a homeroom row, so without this the
     * teacher's mark never reaches the Registrar. One row per student, date
     * and status, listing every affected subject.
     */
    private function pendingSubjectOnly(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->when(
                $studentId === null,
                fn ($q) => $q->where('cr.section_id', $sectionId),
                fn ($q) => $q->where('crs.student_id', $studentId)->where('cr.school_year_id', $schoolYearId),
            )
            ->whereIn('car.status', ['absent', 'tardy'])
            ->where('car.excused_status', 'n_a')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('homeroom_attendance_records as har')
                    ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
                    ->whereColumn('har.student_id', 'crs.student_id')
                    ->whereColumn('had.date', 'cad.date');
            })
            ->select('car.id as record_id', 'car.status', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct()
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $students = Student::whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');

        return $rows
            ->groupBy(fn ($r) => $r->student_id.'|'.$r->date)
            ->map(function (Collection $group) use ($students) {
                $first = $group->first();
                $student = $students->get($first->student_id);

                $referenceId = $group->min('record_id');

                return [
                    'item_key' => 'subject_only:'.$referenceId,
                    'type' => 'subject_only',
                    'reference_id' => $referenceId,
                    'student_id' => $first->student_id,
                    'student_name' => $student
                        ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}")
                        : 'Unknown Student',
                    'date' => $first->date,
                    'infraction_type' => $group->contains('status', 'absent') ? 'subject_absence' : 'subject_tardy',
                    'subjects' => $group->pluck('subject_name')->unique()->values()->all(),
                ];
            })
            ->values();
    }

    /** @param Collection<int, object{class_record_attendance_record_id:int, student_id:int, date:string, subject_name:string}> $rows */
    private function mapCuttingRows(Collection $rows, string $infractionType): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $students = Student::whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');

        // One incident per student and date: every subject involved goes on the same slip.
        return $rows
            ->groupBy(fn ($row) => $row->student_id.'|'.$row->date)
            ->map(function (Collection $group) use ($students, $infractionType) {
                $first = $group->first();
                $student = $students->get($first->student_id);
                $referenceId = $group->min('class_record_attendance_record_id');

                return [
                    'item_key' => 'subject_cutting:'.$referenceId,
                    'type' => 'subject_cutting',
                    'reference_id' => $referenceId,
                    'student_id' => $first->student_id,
                    'student_name' => $student
                        ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}")
                        : 'Unknown Student',
                    'date' => $first->date,
                    'infraction_type' => $infractionType,
                    'subjects' => $group->pluck('subject_name')->unique()->values()->all(),
                ];
            })
            ->values();
    }

    /**
     * Subject/teacher rows still unresolved for one student on one date and
     * status — the source for both the pending-list subjects preview and
     * the issue()-time subjects/notified-teacher snapshot. Deliberately a
     * raw join (matching the rest of this file) since
     * ClassRecordAttendanceRecord has no direct Eloquent relation reaching
     * class_records — see ClassRecordAttendanceRecord's own doc comment.
     *
     * @return Collection<int, object{record_id:int, subject_name:string, teacher_id:int}>
     */
    private function subjectTeacherRows(int $studentId, string $date, string|array $status): Collection
    {
        return DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('crs.student_id', $studentId)
            ->where('cad.date', $date)
            ->whereIn('car.status', (array) $status)
            ->where('car.excused_status', 'n_a')
            ->select('car.id as record_id', 'cr.subject_name', 'cr.teacher_id')
            ->get();
    }

    /** @param bool $notify false when the caller issues inside its own transaction and will call notifyRecipients() after it commits */
    public function issue(array $data, int $issuedByUserId, int $academicTermId, bool $notify = true): AdmissionSlip
    {
        $slip = DB::transaction(function () use ($data, $issuedByUserId, $academicTermId) {
            $slip = AdmissionSlip::create([
                'student_id' => $data['student_id'],
                'section_id' => $data['section_id'],
                'infraction_date' => $data['infraction_date'],
                'infraction_type' => $data['infraction_type'],
                'excused_status' => $data['excused_status'],
                'unexcused_reason' => $data['excused_status'] === 'unexcused' ? ($data['unexcused_reason'] ?? null) : null,
                'unexcused_reason_other' => $data['excused_status'] === 'unexcused' && ($data['unexcused_reason'] ?? null) === 'others' ? ($data['unexcused_reason_other'] ?? null) : null,
                'reason' => $data['reason'] ?? null,
                'offense_count' => $data['offense_count'] ?? null,
                'inclusive_start_date' => $data['inclusive_start_date'] ?? $data['infraction_date'],
                'inclusive_end_date' => $data['inclusive_end_date'] ?? $data['infraction_date'],
                'attachment_type' => $data['attachment_type'] ?? null,
                'supporting_document_path' => $data['supporting_document_path'] ?? null,
                'issued_by' => $issuedByUserId,
                'issued_at' => now(),
            ]);

            if (isset(AdmissionSlip::FLAG_INFRACTIONS[$data['infraction_type']])) {
                [$flagEvent, $flagStatus] = AdmissionSlip::FLAG_INFRACTIONS[$data['infraction_type']];

                $flagRecords = FlagAttendanceRecord::query()
                    ->where('student_id', $data['student_id'])
                    ->where('status', $flagStatus)
                    ->where('excused_status', 'n_a')
                    ->whereHas('attendanceDate', fn ($q) => $q
                        ->where('section_id', $data['section_id'])
                        ->where('date', $data['infraction_date'])
                        ->where('event_type', $flagEvent))
                    ->pluck('id');

                abort_if($flagRecords->isEmpty(), 422, 'This '.AdmissionSlip::FLAG_EVENT_LABELS[$flagEvent].' record has already been resolved.');

                FlagAttendanceRecord::whereIn('id', $flagRecords)
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);

                // Flag attendance has no subject teachers: the slip is signed by the office heads and the adviser only.
                $rows = collect();

                if (empty($data['offense_count']) && $flagStatus === 'absent') {
                    $slip->update(['offense_count' => 1]);
                }
            } elseif (in_array($data['infraction_type'], ['cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy'], true)) {
                $subjectStatus = match ($data['infraction_type']) {
                    'cut_class' => 'cut_class',
                    'subject_tardy' => 'tardy',
                    'subject_absence' => ['absent', 'tardy'], // one slip covers the whole day's subject absences and tardies
                    default => 'absent',
                };
                $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $subjectStatus);

                abort_if($rows->isEmpty(), 422, match ($data['infraction_type']) {
                    'cut_class' => 'This Cut Class incident has already been resolved.',
                    'cutting_suspected' => 'This suspected Cut Class incident has already been resolved.',
                    default => 'This subject attendance record has already been resolved.',
                });

                ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);

                // One slip covers every subject of the incident, so the default count is the number of classes.
                if (empty($data['offense_count']) && $data['infraction_type'] !== 'subject_tardy') {
                    $slip->update(['offense_count' => $rows->pluck('subject_name')->unique()->count()]);
                }
            } else {
                $wholeDayStatus = $data['infraction_type'] === 'absence' ? 'absent' : 'tardy';

                AttendanceRecord::whereHas(
                    'attendanceDate',
                    fn ($q) => $q->where('section_id', $data['section_id'])->where('date', $data['infraction_date']),
                )
                    ->where('student_id', $data['student_id'])
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);

                $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $wholeDayStatus);

                if ($rows->isNotEmpty()) {
                    ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))
                        ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);
                }

                // The same day's Flag Ceremony / Retreat absence or tardy rides on this slip (see wholeDayCoversFlag).
                $coveredEvents = array_values(array_filter(
                    ['flag_ceremony', 'flag_retreat'],
                    fn ($event) => AdmissionSlip::wholeDayCoversFlag($data['infraction_type'], $event),
                ));
                FlagAttendanceRecord::query()
                    ->where('student_id', $data['student_id'])
                    ->whereIn('status', ['absent', 'tardy'])
                    ->where('excused_status', 'n_a')
                    ->whereHas('attendanceDate', fn ($q) => $q
                        ->where('section_id', $data['section_id'])
                        ->where('date', $data['infraction_date'])
                        ->whereIn('event_type', $coveredEvents))
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);
            }

            $subjectsSnapshot = $rows
                ->unique(fn ($r) => $r->subject_name.'|'.$r->teacher_id)
                ->map(fn ($r) => ['subject_name' => $r->subject_name, 'teacher_id' => (int) $r->teacher_id])
                ->values()->all();

            // The slip's "Homeroom Adviser" is the section's own adviser, never the grade-wide coordinator.
            $adviserId = $this->advisoryScope
                ->sectionAdviserUserIdsBySection($academicTermId, [$data['section_id']])
                ->get($data['section_id']);

            // Everyone who signs the slip (office heads, adviser, teachers) is also entitled to open and print it.
            $signers = $this->signing->resolveSigners($adviserId ? (int) $adviserId : null, $subjectsSnapshot);

            $notifiedUserIds = collect([$adviserId])
                ->concat($rows->pluck('teacher_id'))
                ->concat(array_column($signers, 'user_id'))
                ->filter()
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()->all();

            $slip->update([
                'subjects_snapshot' => $subjectsSnapshot,
                'adviser_id' => $adviserId,
                'notified_user_ids' => $notifiedUserIds,
                'signers' => $signers,
                'signer_ids' => array_column($signers, 'user_id'),
            ]);
            $this->signing->forgetCaches(array_column($signers, 'user_id'));

            return $slip;
        });

        $this->closeCoveredRequests($slip, $issuedByUserId);

        if ($notify) {
            $this->notifyRecipients($slip);
        }

        return $slip;
    }

    /**
     * A student's pending request whose items are now ALL resolved (this slip, or one issued
     * directly by the Registrar) is closed as approved, so it never lingers as "pending".
     */
    private function closeCoveredRequests(AdmissionSlip $slip, int $issuedByUserId): void
    {
        $open = AdmissionSlipRequest::where('student_id', $slip->student_id)->where('status', 'pending')->get();
        if ($open->isEmpty()) {
            return;
        }

        $stillPending = $this->pendingForStudent((int) $slip->student_id)->pluck('item_key')->all();

        foreach ($open as $request) {
            $unresolved = collect($request->items)
                ->contains(fn ($i) => in_array($i['type'].':'.$i['reference_id'], $stillPending, true));
            if ($unresolved) {
                continue;
            }

            $request->update([
                'status' => 'approved',
                'reviewed_by' => $issuedByUserId,
                'reviewed_at' => now(),
                'decision_note' => 'A Class Admission Slip was issued by the Registrar.',
                'admission_slip_ids' => [$slip->id],
            ]);
        }
    }

    public function notifyRecipients(AdmissionSlip $slip): void
    {
        if (empty($slip->notified_user_ids)) {
            return;
        }

        $student = Student::find($slip->student_id);
        $studentName = $student
            ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}")
            : 'Unknown Student';
        $formattedDate = Carbon::parse($slip->infraction_date)->format('M j, Y');

        foreach (User::whereIn('id', $slip->notified_user_ids)->get() as $user) {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip',
                referenceNo: 'Slip #'.$slip->id,
                newStatus: ucfirst($slip->excused_status),
                url: $this->signing->isSigner($slip, $user->id)
                    ? route('homeroom-attendance.signatures.index')
                    : route('homeroom-attendance.admission-slips.print', $slip),
                remarks: "{$studentName} — {$slip->infraction_type_label} ({$formattedDate})",
            );
        }
    }
}
