<?php

namespace App\Services\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\DigitalSignature;
use App\Models\HomeroomAttendance\AdmissionSlipClosure;
use App\Models\HomeroomAttendance\AdmissionSlipCorrection;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    /** Infractions still awaiting a slip for ONE section — whole-day (homeroom), teacher-asserted cut class, detected mismatch, subject-only and Flag, newest first. */
    public function pending(int $sectionId): Collection
    {
        return $this->collectPending([$sectionId], null, null);
    }

    /**
     * The same queue for many sections at once (the campus-wide Registrar view). Each source is queried once for
     * all sections and every item carries its `section_id`, so this costs the same handful of queries whether it
     * covers one section or fifty.
     *
     * @param array<int> $sectionIds
     */
    public function pendingForSections(array $sectionIds): Collection
    {
        $sectionIds = array_values(array_unique(array_map('intval', $sectionIds)));

        return $sectionIds === [] ? collect() : $this->collectPending($sectionIds, null, null);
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

        return $this->collectPending([(int) $enrollment->section_id], $studentId, (int) $enrollment->school_year_id)
            ->map(fn (array $item) => $item + ['request_status' => in_array($item['item_key'], $openKeys, true) ? 'pending' : null])
            ->values();
    }

    /**
     * What a pending lookup covers: the section ids, the school year(s) they belong to, and a student => home
     * section map. Subject-level rows are matched by the student's class-record membership (so Science Core /
     * Elective classes, whose class_records.section_id is synthetic, are included) and attributed to the
     * student's HOME section.
     *
     * @param array<int> $sectionIds
     * @return array{sectionIds: array<int>, schoolYearIds: array<int>, studentSection: array<int,int>}
     */
    private function pendingScope(array $sectionIds, ?int $studentId, ?int $schoolYearId): array
    {
        if ($studentId !== null) {
            return [
                'sectionIds' => $sectionIds,
                'schoolYearIds' => $schoolYearId ? [$schoolYearId] : [],
                'studentSection' => [$studentId => $sectionIds[0]],
            ];
        }

        $schoolYearIds = Section::whereIn('id', $sectionIds)->pluck('school_year_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();

        $studentSection = StudentEnrollment::whereIn('section_id', $sectionIds)
            ->where('status', 'enrolled')
            ->when($schoolYearIds, fn ($q) => $q->whereIn('school_year_id', $schoolYearIds))
            ->pluck('section_id', 'student_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return ['sectionIds' => $sectionIds, 'schoolYearIds' => $schoolYearIds, 'studentSection' => $studentSection];
    }

    /** Raw class-record attendance rows joined down to class_records, optionally restricted to the scope's sections/students. */
    private function classRecordRows(array $scope, ?int $studentId, bool $restrictToScope = true): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id');

        if ($studentId !== null) {
            $query->where('crs.student_id', $studentId);
        } elseif ($restrictToScope) {
            $query->where(function ($w) use ($scope) {
                $w->whereIn('cr.section_id', $scope['sectionIds']);
                if ($scope['studentSection']) {
                    $w->orWhereIn('crs.student_id', array_keys($scope['studentSection']));
                }
            });
        }

        return $query->when($scope['schoolYearIds'], fn ($q, $ids) => $q->whereIn('cr.school_year_id', $ids));
    }

    /** @param array<int> $sectionIds */
    private function collectPending(array $sectionIds, ?int $studentId, ?int $schoolYearId): Collection
    {
        $scope = $this->pendingScope($sectionIds, $studentId, $schoolYearId);

        $records = AttendanceRecord::query()
            ->whereIn('status', AttendanceRecord::INFRACTION_STATUSES)
            ->where('excused_status', 'n_a')
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attendanceDate', fn ($q) => $q->whereIn('section_id', $sectionIds))
            ->with(['attendanceDate', 'student'])
            ->get();

        $subjectsByDay = $this->subjectNamesByStudentDay($records);

        $homeroom = $records->map(function (AttendanceRecord $r) use ($subjectsByDay) {
            $infractionType = $r->status === 'absent' ? 'absence' : $r->status;
            $wholeDayStatus = $infractionType === 'absence' ? 'absent' : 'tardy';
            $date = $r->attendanceDate->date->toDateString();

            return [
                'item_key' => 'homeroom:'.$r->id,
                'type' => 'homeroom',
                'reference_id' => $r->id,
                'student_id' => $r->student_id,
                'section_id' => (int) $r->attendanceDate->section_id,
                'student_name' => $this->studentName($r->student),
                'date' => $date,
                'infraction_type' => $infractionType,
                'subjects' => $subjectsByDay[$r->student_id.'|'.$date.'|'.$wholeDayStatus] ?? [],
            ];
        });

        return $homeroom
            ->concat($this->pendingAssertedCutClass($scope, $studentId))
            ->concat($this->pendingSuspectedCuttingInstances($scope, $studentId))
            ->concat($this->pendingSubjectOnly($scope, $studentId))
            ->concat($this->pendingFlag($sectionIds, $studentId, $homeroom))
            ->concat($this->pendingActivity($sectionIds, $studentId, $homeroom))
            ->sortByDesc('date')
            ->values();
    }

    private function studentName(?Student $student): string
    {
        return $student ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}") : 'Unknown Student';
    }

    /**
     * Subject names still unresolved per student, date and whole-day status ("student|date|absent"), fetched in a
     * single query for a whole set of homeroom records instead of one query per record.
     *
     * @param Collection<int, AttendanceRecord> $records
     * @return array<string, array<int, string>>
     */
    private function subjectNamesByStudentDay(Collection $records): array
    {
        if ($records->isEmpty()) {
            return [];
        }

        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->whereIn('crs.student_id', $records->pluck('student_id')->unique()->all())
            ->whereIn('cad.date', $records->map(fn ($r) => $r->attendanceDate->date->toDateString())->unique()->all())
            ->whereIn('car.status', ['absent', 'tardy'])
            ->where('car.excused_status', 'n_a')
            ->select('crs.student_id', 'cad.date', 'car.status', 'cr.subject_name')
            ->get();

        return $rows->groupBy(fn ($r) => $r->student_id.'|'.substr((string) $r->date, 0, 10).'|'.$r->status)
            ->map(fn (Collection $g) => $g->pluck('subject_name')->unique()->values()->all())
            ->all();
    }

    /**
     * Flag Ceremony / Flag Retreat absences and tardies not yet resolved. A record the same day's whole-day
     * homeroom absence/tardy slip will cover (AdmissionSlip::wholeDayCoversFlag) is left out — it rides on that
     * slip instead of asking the student for a second one.
     *
     * @param array<int> $sectionIds
     * @param Collection<int, array> $homeroom the whole-day homeroom items already pending
     */
    private function pendingFlag(array $sectionIds, ?int $studentId, Collection $homeroom): Collection
    {
        $coveringTypes = $homeroom->groupBy(fn ($h) => $h['student_id'].'|'.$h['date'])
            ->map(fn (Collection $g) => $g->pluck('infraction_type')->all());

        return FlagAttendanceRecord::query()
            ->whereIn('status', ['absent', 'tardy'])
            ->where('excused_status', 'n_a')
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attendanceDate', fn ($q) => $q->whereIn('section_id', $sectionIds))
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
                    'section_id' => (int) $r->attendanceDate->section_id,
                    'student_name' => $this->studentName($r->student),
                    'date' => $r->attendanceDate->date->toDateString(),
                    'infraction_type' => AdmissionSlip::flagInfractionFor($event, $r->status),
                    'subjects' => [AdmissionSlip::FLAG_EVENT_LABELS[$event]],
                ];
            })
            ->values();
    }

    /**
     * Activity absences not yet resolved — one item per student and date (an adviser's second activity the same
     * day rides on the same slip). Only activities from AdmissionSlip::ACTIVITY_SLIPS_FROM onward, and only a
     * student who was ON the activity's roster (a record exists) yet missed a session the activity actually held.
     * A whole-day homeroom absence the same day covers it (AdmissionSlip::wholeDayCoversActivity).
     *
     * @param array<int> $sectionIds
     * @param Collection<int, array> $homeroom the whole-day homeroom items already pending
     */
    private function pendingActivity(array $sectionIds, ?int $studentId, Collection $homeroom): Collection
    {
        $coveringTypes = $homeroom->groupBy(fn ($h) => $h['student_id'].'|'.$h['date'])
            ->map(fn (Collection $g) => $g->pluck('infraction_type')->all());

        return ActivityRecord::query()
            ->where('excused_status', 'n_a')
            ->where(fn ($q) => $q->where('am_status', 'absent')->orWhere('pm_status', 'absent'))
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('activityLog', fn ($q) => $q
                ->whereIn('section_id', $sectionIds)
                ->where('activity_date', '>=', AdmissionSlip::ACTIVITY_SLIPS_FROM))
            ->with(['activityLog', 'student'])
            ->get()
            ->filter(fn (ActivityRecord $r) => $r->missedSessions() > 0)
            ->reject(function (ActivityRecord $r) use ($coveringTypes) {
                $date = $r->activityLog->activity_date->toDateString();

                return collect($coveringTypes->get($r->student_id.'|'.$date, []))
                    ->contains(fn ($type) => AdmissionSlip::wholeDayCoversActivity($type));
            })
            ->groupBy(fn (ActivityRecord $r) => $r->student_id.'|'.$r->activityLog->activity_date->toDateString().'|'.$r->activityLog->section_id)
            ->map(function (Collection $group) {
                $first = $group->sortBy('id')->first();

                return [
                    'item_key' => 'activity:'.$first->id,
                    'type' => 'activity',
                    'reference_id' => $first->id,
                    'student_id' => $first->student_id,
                    'section_id' => (int) $first->activityLog->section_id,
                    'student_name' => $this->studentName($first->student),
                    'date' => $first->activityLog->activity_date->toDateString(),
                    'infraction_type' => 'activity_absence',
                    'subjects' => $group->map(fn ($r) => 'Activity: '.$r->activityLog->title)->unique()->values()->all(),
                ];
            })
            ->values();
    }

    /**
     * An Activity record saved AFTER the same day's covering slip was issued (a whole-day absence slip, or an
     * activity slip for another activity that day): stamp it with that slip, so it neither reappears in the queue
     * nor needs a second slip.
     */
    public function linkActivityToExistingSlip(ActivityRecord $record, string $date): void
    {
        if ($record->excused_status !== 'n_a' || $record->missedSessions($record->activityLog) === 0) {
            return;
        }

        $slip = AdmissionSlip::where('student_id', $record->student_id)
            ->where('infraction_date', $date)
            ->whereIn('infraction_type', ['absence', 'activity_absence'])
            ->latest('id')
            ->first();

        if ($slip) {
            $record->update(['excused_status' => $slip->excused_status, 'admission_slip_id' => $slip->id]);
        }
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
    private function pendingAssertedCutClass(array $scope, ?int $studentId): Collection
    {
        $rows = $this->classRecordRows($scope, $studentId)
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', 'n_a')
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name', 'cr.section_id as source_section_id')
            ->distinct()
            ->get();

        return $this->mapCuttingRows($rows, 'cut_class', $scope);
    }

    /** Subject Absent + Homeroom Present/Tardy on the same date, not yet resolved — a secondary safety net for a teacher who didn't use the Cut Class status directly. */
    private function pendingSuspectedCuttingInstances(array $scope, ?int $studentId): Collection
    {
        $rows = $this->classRecordRows($scope, $studentId, restrictToScope: false)
            ->join('homeroom_attendance_dates as had', function ($join) use ($scope) {
                $join->on('had.date', '=', 'cad.date')->whereIn('had.section_id', $scope['sectionIds']);
            })
            ->join('homeroom_attendance_records as har', function ($join) {
                $join->on('har.homeroom_attendance_date_id', '=', 'had.id')
                    ->on('har.student_id', '=', 'crs.student_id');
            })
            ->where('car.status', 'absent')
            ->where('car.excused_status', 'n_a')
            ->whereIn('har.status', ['present', 'tardy'])
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name', 'had.section_id as source_section_id')
            ->distinct();

        $rows = ActivityRecord::excludeAttended(AttendanceCutExemption::excludeFrom($rows))->get();

        return $this->mapCuttingRows($rows, 'cutting_suspected', $scope);
    }

    /**
     * Subject-teacher Absent/Tardy with NO homeroom record for that student
     * and date (adviser never took homeroom, or the student has no row) —
     * the other three sources all need a homeroom row, so without this the
     * teacher's mark never reaches the Registrar. One row per student, date
     * and status, listing every affected subject.
     */
    private function pendingSubjectOnly(array $scope, ?int $studentId): Collection
    {
        $rows = $this->classRecordRows($scope, $studentId)
            ->whereIn('car.status', ['absent', 'tardy'])
            ->where('car.excused_status', 'n_a')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('homeroom_attendance_records as har')
                    ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
                    ->whereColumn('har.student_id', 'crs.student_id')
                    ->whereColumn('had.date', 'cad.date');
            })
            ->select('car.id as record_id', 'car.status', 'crs.student_id', 'cad.date', 'cr.subject_name', 'cr.section_id as source_section_id')
            ->distinct()
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $students = Student::whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');

        return $rows
            ->groupBy(fn ($r) => $r->student_id.'|'.$r->date)
            ->map(function (Collection $group) use ($students, $scope) {
                $first = $group->first();
                $referenceId = $group->min('record_id');

                return [
                    'item_key' => 'subject_only:'.$referenceId,
                    'type' => 'subject_only',
                    'reference_id' => $referenceId,
                    'student_id' => $first->student_id,
                    'section_id' => (int) ($scope['studentSection'][$first->student_id] ?? $first->source_section_id),
                    'student_name' => $this->studentName($students->get($first->student_id)),
                    'date' => $first->date,
                    'infraction_type' => $group->contains('status', 'absent') ? 'subject_absence' : 'subject_tardy',
                    'subjects' => $group->pluck('subject_name')->unique()->values()->all(),
                ];
            })
            ->values();
    }

    /** @param Collection<int, object{class_record_attendance_record_id:int, student_id:int, date:string, subject_name:string, source_section_id:int}> $rows */
    private function mapCuttingRows(Collection $rows, string $infractionType, array $scope): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $students = Student::whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');

        // One incident per student and date: every subject involved goes on the same slip.
        return $rows
            ->groupBy(fn ($row) => $row->student_id.'|'.$row->date)
            ->map(function (Collection $group) use ($students, $infractionType, $scope) {
                $first = $group->first();
                $referenceId = $group->min('class_record_attendance_record_id');

                return [
                    'item_key' => 'subject_cutting:'.$referenceId,
                    'type' => 'subject_cutting',
                    'reference_id' => $referenceId,
                    'student_id' => $first->student_id,
                    'section_id' => (int) ($scope['studentSection'][$first->student_id] ?? $first->source_section_id),
                    'student_name' => $this->studentName($students->get($first->student_id)),
                    'date' => $first->date,
                    'infraction_type' => $infractionType,
                    'subjects' => $group->pluck('subject_name')->unique()->values()->all(),
                ];
            })
            ->values();
    }

    /**
     * Resolve the attendance rows an infraction stands for by stamping them with $stamp (Excused/Unexcused plus
     * either the issued slip's id or a Registrar closure's id). The single place that knows which rows belong to
     * an infraction, so issuing a slip and closing without one can never drift apart.
     *
     * @param array<string, mixed> $stamp  columns to write on every resolved source row
     * @param bool $requirePending         refuse when nothing is still pending (used by close, which has no slip row to fail on)
     * @return Collection subject/teacher rows resolved (empty for flag and homeroom-only infractions)
     */
    private function stampSourceRows(array $data, array $stamp, bool $requirePending = false): Collection
    {
        $type = $data['infraction_type'];

        if (isset(AdmissionSlip::FLAG_INFRACTIONS[$type])) {
            [$flagEvent, $flagStatus] = AdmissionSlip::FLAG_INFRACTIONS[$type];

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

            FlagAttendanceRecord::whereIn('id', $flagRecords)->update($stamp);

            // Flag attendance has no subject teachers: the slip is signed by the office heads and the adviser only.
            return collect();
        }

        if ($type === 'activity_absence') {
            $records = $this->activityAbsenceRecords($data['student_id'], $data['section_id'], $data['infraction_date']);

            abort_if($records->isEmpty(), 422, 'This activity absence has already been resolved.');

            ActivityRecord::whereIn('id', $records->pluck('id'))->update($stamp);

            // Activity attendance has no subject teachers: the slip is signed by the office heads and the adviser only.
            return collect();
        }

        if (in_array($type, ['cut_class', 'cutting_suspected', 'subject_absence', 'subject_tardy'], true)) {
            $subjectStatus = match ($type) {
                'cut_class' => 'cut_class',
                'subject_tardy' => 'tardy',
                'subject_absence' => ['absent', 'tardy'], // one slip covers the whole day's subject absences and tardies
                default => 'absent',
            };
            $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $subjectStatus);

            abort_if($rows->isEmpty(), 422, match ($type) {
                'cut_class' => 'This Cut Class incident has already been resolved.',
                'cutting_suspected' => 'This suspected Cut Class incident has already been resolved.',
                default => 'This subject attendance record has already been resolved.',
            });

            ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))->update($stamp);

            return $rows;
        }

        $wholeDayStatus = $type === 'absence' ? 'absent' : 'tardy';

        $homeroom = AttendanceRecord::whereHas(
            'attendanceDate',
            fn ($q) => $q->where('section_id', $data['section_id'])->where('date', $data['infraction_date']),
        )->where('student_id', $data['student_id']);

        if ($requirePending) {
            abort_unless(
                (clone $homeroom)->where('status', $wholeDayStatus)->where('excused_status', 'n_a')->exists(),
                422,
                'This '.AdmissionSlip::INFRACTION_TYPE_LABELS[$type].' has already been resolved.',
            );
        }

        $homeroom->update($stamp);

        $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $wholeDayStatus);

        if ($rows->isNotEmpty()) {
            ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))->update($stamp);
        }

        // The same day's Flag Ceremony / Retreat absence or tardy rides on this slip (see wholeDayCoversFlag).
        $coveredEvents = array_values(array_filter(
            ['flag_ceremony', 'flag_retreat'],
            fn ($event) => AdmissionSlip::wholeDayCoversFlag($type, $event),
        ));
        FlagAttendanceRecord::query()
            ->where('student_id', $data['student_id'])
            ->whereIn('status', ['absent', 'tardy'])
            ->where('excused_status', 'n_a')
            ->whereHas('attendanceDate', fn ($q) => $q
                ->where('section_id', $data['section_id'])
                ->where('date', $data['infraction_date'])
                ->whereIn('event_type', $coveredEvents))
            ->update($stamp);

        // A whole-day absence also covers the same day's activity absences (see wholeDayCoversActivity).
        if (AdmissionSlip::wholeDayCoversActivity($type)) {
            $covered = $this->activityAbsenceRecords($data['student_id'], $data['section_id'], $data['infraction_date']);
            if ($covered->isNotEmpty()) {
                ActivityRecord::whereIn('id', $covered->pluck('id'))->update($stamp);
            }
        }

        return $rows;
    }

    /**
     * The unresolved activity records for one student on one date that actually missed a held session.
     *
     * @return Collection<int, ActivityRecord>
     */
    private function activityAbsenceRecords(int $studentId, int $sectionId, string $date): Collection
    {
        return ActivityRecord::query()
            ->where('student_id', $studentId)
            ->where('excused_status', 'n_a')
            ->whereHas('activityLog', fn ($q) => $q->where('section_id', $sectionId)->where('activity_date', $date))
            ->with('activityLog')
            ->get()
            ->filter(fn (ActivityRecord $r) => $r->missedSessions() > 0)
            ->values();
    }

    // ── Close without issuing a slip ───────────────────────────────────────────

    /**
     * Close ONE pending item without issuing a slip (e.g. it was already issued manually on paper). The source
     * rows get the chosen Excused/Unexcused value and the closure's id, so they leave the pending queue and every
     * report keeps counting them correctly. Throws a 422 HttpException when the item is no longer pending.
     *
     * @param array{student_id:int, section_id:int, infraction_date:string, infraction_type:string, excused_status:string, reason_code:string, reason_other?:?string, remarks?:?string} $data
     */
    public function close(array $data, int $closedByUserId, ?string $batch = null): AdmissionSlipClosure
    {
        return DB::transaction(function () use ($data, $closedByUserId, $batch) {
            $closure = AdmissionSlipClosure::create([
                'student_id' => $data['student_id'],
                'section_id' => $data['section_id'],
                'school_year_id' => Section::whereKey($data['section_id'])->value('school_year_id'),
                'infraction_date' => $data['infraction_date'],
                'infraction_type' => $data['infraction_type'],
                'excused_status' => $data['excused_status'],
                'reason_code' => $data['reason_code'],
                'reason_other' => $data['reason_code'] === 'others' ? ($data['reason_other'] ?? null) : null,
                'remarks' => $data['remarks'] ?? null,
                'batch' => $batch,
                'closed_by' => $closedByUserId,
                'closed_at' => now(),
            ]);

            $this->stampSourceRows(
                $data,
                ['excused_status' => $data['excused_status'], 'admission_slip_closure_id' => $closure->id],
                requirePending: true,
            );

            $this->closeResolvedRequests(
                (int) $data['student_id'],
                $closedByUserId,
                'Closed by the Registrar without a new slip ('.$closure->reason_label.').',
            );

            return $closure;
        });
    }

    /**
     * Close many pending items. Each item is closed in its own transaction, so one that is no longer pending
     * (someone resolved it meanwhile) is skipped without undoing the rest.
     *
     * @param array<int, array{student_id:int, section_id:int, infraction_date:string, infraction_type:string, excused_status?:?string}> $items
     * @param array{excused_status:string, reason_code:string, reason_other?:?string, remarks?:?string} $defaults
     * @return array{closed:int, skipped:int}
     */
    public function closeMany(array $items, array $defaults, int $closedByUserId, ?string $batch = null): array
    {
        $closed = 0;
        $skipped = 0;
        $seen = [];

        foreach ($items as $item) {
            $key = $item['student_id'].'|'.$item['section_id'].'|'.$item['infraction_date'].'|'.$item['infraction_type'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            try {
                $this->close([
                    'student_id' => (int) $item['student_id'],
                    'section_id' => (int) $item['section_id'],
                    'infraction_date' => $item['infraction_date'],
                    'infraction_type' => $item['infraction_type'],
                    'excused_status' => $item['excused_status'] ?? $defaults['excused_status'],
                    'reason_code' => $defaults['reason_code'],
                    'reason_other' => $defaults['reason_other'] ?? null,
                    'remarks' => $defaults['remarks'] ?? null,
                ], $closedByUserId, $batch);
                $closed++;
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 422) {
                    throw $e;
                }
                $skipped++;
            }
        }

        return ['closed' => $closed, 'skipped' => $skipped];
    }

    /** Undo a closure: its rows go back to the pending queue. Rows a slip has since claimed are left untouched. */
    public function reopen(AdmissionSlipClosure $closure, int $reopenedByUserId): AdmissionSlipClosure
    {
        return DB::transaction(function () use ($closure, $reopenedByUserId) {
            $locked = AdmissionSlipClosure::lockForUpdate()->findOrFail($closure->id);
            abort_if($locked->reopened_at !== null, 422, 'This closure was already reopened.');

            foreach ([AttendanceRecord::class, FlagAttendanceRecord::class, ActivityRecord::class, ClassRecordAttendanceRecord::class] as $model) {
                $model::where('admission_slip_closure_id', $locked->id)
                    ->whereNull('admission_slip_id')
                    ->update(['excused_status' => 'n_a', 'admission_slip_closure_id' => null]);
            }

            $locked->update(['reopened_by' => $reopenedByUserId, 'reopened_at' => now()]);

            return $locked;
        });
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

            $rows = $this->stampSourceRows($data, ['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);

            if (empty($data['offense_count'])) {
                if ($data['infraction_type'] === 'flag_ceremony_absence' || $data['infraction_type'] === 'flag_retreat_absence') {
                    $slip->update(['offense_count' => 1]);
                } elseif ($data['infraction_type'] === 'activity_absence') {
                    // One count per missed AM/PM session across the day's activities.
                    $slip->update(['offense_count' => max(1, ActivityRecord::where('admission_slip_id', $slip->id)->with('activityLog')->get()
                        ->sum(fn (ActivityRecord $r) => $r->missedSessions()))]);
                } elseif (in_array($data['infraction_type'], ['cut_class', 'cutting_suspected', 'subject_absence'], true)) {
                    // One slip covers every subject of the incident, so the default count is the number of classes.
                    $slip->update(['offense_count' => $rows->pluck('subject_name')->unique()->count()]);
                }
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
        $this->closeResolvedRequests((int) $slip->student_id, $issuedByUserId, 'A Class Admission Slip was issued by the Registrar.', [$slip->id]);
    }

    /** @param array<int> $slipIds */
    private function closeResolvedRequests(int $studentId, int $byUserId, string $note, array $slipIds = []): void
    {
        $open = AdmissionSlipRequest::where('student_id', $studentId)->where('status', 'pending')->get();
        if ($open->isEmpty()) {
            return;
        }

        $stillPending = $this->pendingForStudent($studentId)->pluck('item_key')->all();

        foreach ($open as $request) {
            $unresolved = collect($request->items)
                ->contains(fn ($i) => in_array($i['type'].':'.$i['reference_id'], $stillPending, true));
            if ($unresolved) {
                continue;
            }

            $request->update([
                'status' => 'approved',
                'reviewed_by' => $byUserId,
                'reviewed_at' => now(),
                'decision_note' => $note,
                'admission_slip_ids' => $slipIds,
            ]);
        }
    }

    /**
     * Fields whose change alters what the signers attested to (the determination, its reason, the count and the
     * inclusive dates). Changing any of them invalidates every signature so each signer signs the corrected slip.
     */
    public const MATERIAL_FIELDS = [
        'excused_status', 'unexcused_reason', 'unexcused_reason_other',
        'offense_count', 'inclusive_start_date', 'inclusive_end_date',
    ];

    /** @return array<int, class-string> the attendance models an issued slip stamps */
    private function stampedModels(): array
    {
        return [AttendanceRecord::class, FlagAttendanceRecord::class, ActivityRecord::class, ClassRecordAttendanceRecord::class];
    }

    /**
     * Registrar correction of an ISSUED slip. The student, section, date and type stay fixed (they tie the slip to
     * its attendance rows; use void() to redo those). A change of determination is carried onto the stamped
     * attendance rows so reports stay right. A material change (see MATERIAL_FIELDS) deletes all signatures; the
     * signers stay on the slip, so it returns to each signer's "For Signatures" queue.
     *
     * @param array{excused_status:string, unexcused_reason?:?string, unexcused_reason_other?:?string, reason?:?string, offense_count?:?int, inclusive_start_date?:?string, inclusive_end_date?:?string, attachment_type?:?string, supporting_document_path?:?string} $data
     *        supporting_document_path: omit to keep the document, null to remove it, a key to replace it
     * @return array{slip:AdmissionSlip, changes:array<string, array{from:mixed,to:mixed}>, material:bool, rows_updated:int}
     */
    public function correct(AdmissionSlip $slip, array $data, int $byUserId, string $reason): array
    {
        $result = DB::transaction(function () use ($slip, $data, $byUserId, $reason) {
            $locked = AdmissionSlip::lockForUpdate()->findOrFail($slip->id);

            $blank = fn ($v) => (is_string($v) && trim($v) === '') ? null : $v;
            $start = fn (AdmissionSlip $s) => ($s->inclusive_start_date ?? $s->infraction_date)?->toDateString();
            $end = fn (AdmissionSlip $s) => ($s->inclusive_end_date ?? $s->inclusive_start_date ?? $s->infraction_date)?->toDateString();

            $excused = $data['excused_status'];
            $others = $excused === 'unexcused' && ($data['unexcused_reason'] ?? null) === 'others';

            $new = [
                'excused_status' => $excused,
                'unexcused_reason' => $excused === 'unexcused' ? $blank($data['unexcused_reason'] ?? null) : null,
                'unexcused_reason_other' => $others ? $blank($data['unexcused_reason_other'] ?? null) : null,
                'reason' => $blank($data['reason'] ?? null),
                'offense_count' => isset($data['offense_count']) ? (int) $data['offense_count'] : $locked->offense_count,
                'inclusive_start_date' => $blank($data['inclusive_start_date'] ?? null) ?? $start($locked),
                'inclusive_end_date' => $blank($data['inclusive_end_date'] ?? null) ?? $end($locked),
                'attachment_type' => $blank($data['attachment_type'] ?? null),
            ];
            if (array_key_exists('supporting_document_path', $data)) {
                $new['supporting_document_path'] = $data['supporting_document_path'];
            }

            $old = [
                'excused_status' => $locked->excused_status,
                'unexcused_reason' => $blank($locked->unexcused_reason),
                'unexcused_reason_other' => $blank($locked->unexcused_reason_other),
                'reason' => $blank($locked->reason),
                'offense_count' => $locked->offense_count,
                'inclusive_start_date' => $start($locked),
                'inclusive_end_date' => $end($locked),
                'attachment_type' => $blank($locked->attachment_type),
                'supporting_document_path' => $locked->supporting_document_path,
            ];

            $changes = [];
            foreach ($new as $field => $value) {
                if (($old[$field] ?? null) !== $value) {
                    $changes[$field] = ['from' => $old[$field] ?? null, 'to' => $value];
                }
            }
            abort_if($changes === [], 422, 'Nothing was changed.');

            $locked->update($new + ['corrected_at' => now(), 'corrected_by' => $byUserId]);

            $rowsUpdated = 0;
            if (isset($changes['excused_status'])) {
                foreach ($this->stampedModels() as $model) {
                    $rowsUpdated += $model::where('admission_slip_id', $locked->id)->update(['excused_status' => $excused]);
                }
            }

            $material = array_intersect(array_keys($changes), self::MATERIAL_FIELDS) !== [];
            $invalidated = [];
            if ($material) {
                $signatures = DigitalSignature::where('signable_type', AdmissionSlip::class)->where('signable_id', $locked->id);
                $invalidated = (clone $signatures)->get()
                    ->map(fn ($s) => ['signer_id' => (int) $s->signer_id, 'signed_at' => $s->signed_at?->toIso8601String()])->all();
                $signatures->delete();
            }

            AdmissionSlipCorrection::create([
                'slip_id' => $locked->id,
                'action' => 'correct',
                'user_id' => $byUserId,
                'reason' => $reason,
                'changes' => ['fields' => $changes, 'signatures_invalidated' => $invalidated, 'attendance_rows_updated' => $rowsUpdated],
            ]);

            return ['slip' => $locked, 'changes' => $changes, 'material' => $material, 'rows_updated' => $rowsUpdated];
        });

        $this->signing->forgetCaches($result['slip']->signer_ids ?? []);
        $this->notifyChange($result['slip'], $byUserId, 'Corrected', $result['material']);

        return $result;
    }

    /**
     * Void an issued slip: its attendance rows go back to Pending (Excused/Unexcused undone), so a new, correct
     * slip can be issued. The slip row is kept, hidden everywhere, with who voided it and why.
     */
    public function void(AdmissionSlip $slip, int $byUserId, string $reason): AdmissionSlip
    {
        $voided = DB::transaction(function () use ($slip, $byUserId, $reason) {
            $locked = AdmissionSlip::lockForUpdate()->findOrFail($slip->id);

            $returned = 0;
            foreach ($this->stampedModels() as $model) {
                $returned += $model::where('admission_slip_id', $locked->id)
                    ->update(['excused_status' => 'n_a', 'admission_slip_id' => null]);
            }

            $locked->update(['voided_at' => now(), 'voided_by' => $byUserId, 'void_reason' => $reason]);

            AdmissionSlipCorrection::create([
                'slip_id' => $locked->id,
                'action' => 'void',
                'user_id' => $byUserId,
                'reason' => $reason,
                'changes' => ['attendance_rows_returned_to_pending' => $returned],
            ]);

            return $locked;
        });

        $this->signing->forgetCaches($voided->signer_ids ?? []);
        $this->notifyChange($voided, $byUserId, 'Voided', false);

        return $voided;
    }

    /** Tell everyone on the slip it changed; signers are asked to sign again after a material correction. */
    private function notifyChange(AdmissionSlip $slip, int $byUserId, string $status, bool $needsSignature): void
    {
        if (empty($slip->notified_user_ids)) {
            return;
        }

        $student = Student::find($slip->student_id);
        $studentName = $student ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}") : 'Unknown Student';
        $summary = "{$studentName} — {$slip->infraction_type_label} (".Carbon::parse($slip->infraction_date)->format('M j, Y').')';

        foreach (User::whereIn('id', $slip->notified_user_ids)->where('id', '<>', $byUserId)->get() as $user) {
            $mustSign = $needsSignature && $this->signing->isSigner($slip, $user->id);

            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip',
                referenceNo: 'Slip #'.$slip->id,
                newStatus: $mustSign ? $status.', please sign again' : $status,
                url: $status === 'Corrected' && ! $mustSign
                    ? route('homeroom-attendance.admission-slips.print', $slip)
                    : route('homeroom-attendance.signatures.index'),
                remarks: $summary,
            );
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
