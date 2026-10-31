<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Services\ClassRecord\QuarterRosterSeeder;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\HomeroomAttendance\AttendanceCutExemption;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\ClassRecord\ClinicExcusedCutClassService;
use App\Services\HomeroomAttendance\SubjectAttendanceSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ClassRecordAttendanceController extends Controller
{
    public function __construct(
        private readonly ClassRecordMonitorScopeService $monitorScope,
        private readonly SubjectAttendanceSyncService $subjectSync,
        private readonly ClinicExcusedCutClassService $clinicExcuses,
    ) {}

    private function isAdmin(): bool
    {
        return Auth::user()->hasPermission('class-records.admin');
    }

    /** Read-only access: admin, the owning teacher, or a scoped monitor (CID Chief / AUH). */
    private function canView(ClassRecord $classRecord): bool
    {
        return $classRecord->canView(Auth::user())
            || $this->monitorScope->canView(Auth::user(), $classRecord);
    }

    /**
     * The quarter row only exists once the teacher has touched that quarter
     * elsewhere in the class record, so write paths create it on demand (as
     * every other class-record controller does) instead of 404ing.
     */
    private function resolveQuarter(ClassRecord $classRecord, int $q): ClassRecordQuarter
    {
        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');

        return app(QuarterRosterSeeder::class)->resolve($classRecord, $q);
    }

    /**
     * Resolves and validates the subject_id scope for an attendance request.
     * On a normal (non-shared) record this is always null — nothing to scope.
     * On a shared PEHM record, a non-admin caller must own the requested
     * subject; omitting it defaults to the caller's own subject when they
     * only own one (so existing single-subject-per-teacher UIs keep working
     * without having to pass it explicitly).
     */
    private function resolveSubjectId(ClassRecord $classRecord, ?int $requestedSubjectId): ?int
    {
        if ($classRecord->coTeachers->isEmpty()) {
            return null;
        }

        if ($requestedSubjectId !== null) {
            if (! $this->isAdmin()) {
                abort_unless(
                    $classRecord->canEdit(Auth::user(), $requestedSubjectId),
                    403,
                    'You do not have edit access to that subject on this class record.',
                );
            }

            return $requestedSubjectId;
        }

        // No subject specified — default to the caller's own subject if they
        // own exactly one on this shared record (the common case: a subject
        // teacher's own attendance tab). Admins/monitors with no owned
        // subject fall through to null (all dates, read-only aggregate).
        // (Includes subjects of a teacher this user currently covers — Access Control → Delegations.)
        $ownSubjectIds = $classRecord->coTeachers
            ->whereIn('user_id', Auth::user()->actingIds('class_records'))
            ->pluck('subject_id')
            ->unique();

        return $ownSubjectIds->count() === 1 ? $ownSubjectIds->first() : null;
    }

    // ── GET /class-records/{cr}/quarters/{q}/attendance ───────────────────────

    public function index(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        abort_unless($this->canView($classRecord), 403);

        abort_unless(in_array($q, [1, 2, 3, 4]), 422, 'Quarter must be 1-4.');
        $subjectId = $this->resolveSubjectId($classRecord, $request->integer('subject_id') ?: null);

        // Read-only (monitors/admins land here too): never create the row.
        $quarter = ClassRecordQuarter::where('class_record_id', $classRecord->id)->where('quarter', $q)->first();
        if (! $quarter) {
            return response()->json(['dates' => [], 'records' => [], 'subject_id' => $subjectId]);
        }

        $dates = ClassRecordAttendanceDate::where('class_record_quarter_id', $quarter->id)
            ->where('subject_id', $subjectId)
            ->orderBy('date')
            ->get(['id', 'date', 'sort_order', 'subject_id']);

        $conflicts = $this->homeroomConflicts($classRecord, $dates, $quarter, $subjectId);
        $this->flagSuspensions($classRecord, $dates, $subjectId);

        $records = ClassRecordAttendanceRecord::whereHas('attendanceDate', fn ($sq) => $sq->where('class_record_quarter_id', $quarter->id)->where('subject_id', $subjectId)
        )
            ->get([
            'id',
            'class_record_attendance_date_id',
            'class_record_student_id',
            'status',
            'excused_status',
            'admission_slip_id',
            'admission_slip_closure_id',
            'clinic_consultation_id',
            'excused_by',
            'excused_at',
            'synced_from_homeroom',
            'incomplete_uniform',
            'remarks',
        ])
            ->mapWithKeys(fn ($r) => [
            "{$r->class_record_student_id}_{$r->class_record_attendance_date_id}" => [
                'id' => $r->id,
                'homeroom_conflict' => isset($conflicts[$r->id]),
                'status' => $r->status,
                'excused' => $r->excused_status,
                'resolution_source' => $r->clinic_consultation_id
                    ? 'clinic'
                    : ($r->admission_slip_id || $r->admission_slip_closure_id ? 'registrar' : null),
                'clinic_reference' => $r->clinic_consultation_id
                    ? 'CS-'.str_pad((string) $r->clinic_consultation_id, 6, '0', STR_PAD_LEFT)
                    : null,
                'excused_at' => $r->excused_at?->toIso8601String(),
                'synced' => $r->synced_from_homeroom,
                'incomplete_uniform' => $r->incomplete_uniform,
                'remarks' => $r->remarks,
            ],
        ]);

        return response()->json(['dates' => $dates, 'records' => $records, 'subject_id' => $subjectId]);
    }

    /**
     * Ids of this grid's records that homeroom contradicts: the subject says Absent (unresolved) while the
     * student's homeroom for that date says Present/Tardy, on a date that is not an activity day. Read-only
     * signal for the teacher; mirrors the "suspected cut" rule so what is badged is what would be inferred.
     *
     * @return array<int,true> record id => true
     */
    private function homeroomConflicts(ClassRecord $classRecord, $dates, ClassRecordQuarter $quarter, ?int $subjectId): array
    {
        $candidates = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->where('cad.class_record_quarter_id', $quarter->id)
            ->where('cad.subject_id', $subjectId)
            ->where('car.status', 'absent')
            ->where('car.excused_status', 'n_a')
            ->whereNotNull('crs.student_id')
            ->get(['car.id as car_id', 'crs.student_id', 'cad.date']);
        if ($candidates->isEmpty()) {
            return [];
        }

        $homeroom = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->whereIn('har.student_id', $candidates->pluck('student_id')->unique())
            ->whereIn('had.date', $candidates->pluck('date')->unique())
            ->whereIn('har.status', ['present', 'tardy'])
            ->get(['har.student_id', 'had.date'])
            ->mapWithKeys(fn ($h) => ["{$h->student_id}|".substr((string) $h->date, 0, 10) => true]);

        $exempt = array_flip(AttendanceCutExemption::exemptDates(
            $candidates->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all(),
            (int) $classRecord->section?->levelid,
        ));

        $out = [];
        foreach ($candidates as $c) {
            $date = substr((string) $c->date, 0, 10);
            if (isset($homeroom["{$c->student_id}|{$date}"]) && ! isset($exempt[$date])) {
                $out[$c->car_id] = true;
            }
        }

        return $out;
    }

    // ── POST /class-records/{cr}/quarters/{q}/attendance/dates ────────────────

    public function storeDates(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'subject_id' => 'nullable|integer|exists:subjects,id',
        ]);
        $subjectId = $this->resolveSubjectId($classRecord, $validated['subject_id'] ?? null);
        abort_unless($classRecord->canEdit(Auth::user(), $subjectId), 403);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');

        $maxOrder = ClassRecordAttendanceDate::where('class_record_quarter_id', $quarter->id)
            ->where('subject_id', $subjectId)
            ->max('sort_order') ?? 0;

        $date = ClassRecordAttendanceDate::firstOrCreate(
            ['class_record_quarter_id' => $quarter->id, 'subject_id' => $subjectId, 'date' => $validated['date']],
            ['sort_order' => $maxOrder + 1]
        );

        // Explicitly persist a "present" record for every active student on
        // this date the moment it's added — not just an implied UI default.
        // Before this, a cell showed "P" on screen purely because no DB row
        // existed yet; anything reading the table directly (exports, other
        // reports) saw the date as blank until the teacher hit Save. Only
        // inserts missing rows — never overwrites a row that already exists
        // (e.g. re-adding a date that still has records from before, or a
        // date created moments earlier by SubjectAttendanceSyncService).
        $studentIds = ClassRecordStudent::where('class_record_quarter_id', $quarter->id)
            ->where('is_active', true)
            ->pluck('id');

        if ($studentIds->isNotEmpty()) {
            $existingStudentIds = ClassRecordAttendanceRecord::where('class_record_attendance_date_id', $date->id)
                ->whereIn('class_record_student_id', $studentIds)
                ->pluck('class_record_student_id');

            $missingStudentIds = $studentIds->diff($existingStudentIds);

            if ($missingStudentIds->isNotEmpty()) {
                $now = now();
                $rows = $missingStudentIds->map(fn ($studentId) => [
                    'class_record_attendance_date_id' => $date->id,
                    'class_record_student_id' => $studentId,
                    'status' => 'present',
                    'excused_status' => 'n_a',
                    'synced_from_homeroom' => false,
                    'incomplete_uniform' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all();

                DB::table('class_record_attendance_records')->insert($rows);
            }
        }

        // Warn (never block) when this class's meetings that day fall inside a time-bounded suspension.
        $this->flagSuspensions($classRecord, collect([$date]), $subjectId);

        return response()->json($date);
    }

    /** Sets `suspension` (the covering window, or null) on each date so the grid can mark classes that were not held. */
    private function flagSuspensions(ClassRecord $classRecord, $dates, ?int $subjectId): void
    {
        $map = $dates->mapWithKeys(fn ($d) => [$d->id => $d->date->toDateString()])->all();
        $found = $this->subjectSync->suspensionsFor($classRecord, $subjectId, $map);
        $dates->each(fn ($d) => $d->setAttribute('suspension', $found[$d->id] ?? null));
    }

    // ── DELETE /class-records/{cr}/quarters/{q}/attendance/dates/{date} ───────

    public function destroyDate(ClassRecord $classRecord, int $q, ClassRecordAttendanceDate $attendanceDate): JsonResponse
    {
        // The date itself already carries the subject scope it belongs to —
        // no need (and no way, for a DELETE with no body) to accept it from
        // the request.
        abort_unless($classRecord->canEdit(Auth::user(), $attendanceDate->subject_id), 403);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_unless($attendanceDate->class_record_quarter_id === $quarter->id, 404);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        abort_if(
            $attendanceDate->records()->where('excused_status', '<>', 'n_a')->exists(),
            422,
            'This date contains resolved attendance and cannot be removed.',
        );

        $attendanceDate->delete();

        return response()->json(['message' => 'Date removed.']);
    }

    // ── POST /class-records/{cr}/quarters/{q}/attendance/records ─────────────

    public function upsert(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $validated = $request->validate([
            'subject_id' => 'nullable|integer|exists:subjects,id',
            'records' => 'required|array|min:1',
            'records.*.date_id' => 'required|integer|exists:class_record_attendance_dates,id',
            'records.*.student_id' => 'required|integer|exists:class_record_students,id',
            // Present/Absent/Tardy/Cut Class. Excused/Unexcused is no longer a
            // status a subject teacher picks; it's set by the Homeroom
            // Adviser/Registrar's Class Admission Slip workflow instead.
            // Cut Class (CIM 3.6/3.6.2) can only be witnessed and asserted by
            // the subject teacher — the student was on campus but skipped or
            // left this specific class period — so it's only ever set here,
            // never on the Homeroom whole-day attendance.
            'records.*.status' => 'nullable|in:present,absent,tardy,cut_class',
            // Optional subject-period context. Remarks do not sync into the
            // Homeroom whole-day record because they describe different scopes.
            'records.*.remarks' => 'nullable|string|max:500',
            // Incomplete Uniform (IU) is an independent flag, not a status —
            // a student can be Present AND flagged IU on the same day. Synced
            // one-directionally into Homeroom's own `incomplete_uniform`
            // column (never the other way, and never clearing a box the
            // adviser already checked themselves).
            'records.*.incomplete_uniform' => 'sometimes|boolean',
        ]);
        $subjectId = $this->resolveSubjectId($classRecord, $validated['subject_id'] ?? null);
        abort_unless($classRecord->canEdit(Auth::user(), $subjectId), 403);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $quarter = $this->resolveQuarter($classRecord, $q);
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');

        // "exists" only proves the IDs are valid rows *somewhere* — without this,
        // a teacher could pass a date_id/student_id belonging to another class
        // record (or another subject on this same shared record) entirely and
        // delete or overwrite someone else's attendance data.
        $dateIds = collect($validated['records'])->pluck('date_id')->unique();
        $validDates = ClassRecordAttendanceDate::whereIn('id', $dateIds)
            ->where('class_record_quarter_id', $quarter->id)
            ->where('subject_id', $subjectId)
            ->get(['id', 'date'])
            ->keyBy('id');
        abort_if(
            $validDates->count() !== $dateIds->count(),
            422,
            $subjectId === null
                ? 'One or more dates do not belong to this quarter.'
                : 'One or more dates do not belong to this quarter/subject.',
        );

        $studentIds = collect($validated['records'])->pluck('student_id')->unique();
        $validStudents = ClassRecordStudent::whereIn('id', $studentIds)
            ->where('class_record_quarter_id', $quarter->id)
            ->get(['id', 'student_id'])
            ->keyBy('id');
        abort_if($validStudents->count() !== $studentIds->count(), 422, 'One or more students do not belong to this class record.');

        // A Registrar admission slip or a teacher-verified clinic slip is an
        // audited resolution. The normal bulk attendance save may preserve
        // it, but must never silently change the underlying status.
        $resolvedRecords = ClassRecordAttendanceRecord::query()
            ->whereIn('class_record_attendance_date_id', $dateIds)
            ->whereIn('class_record_student_id', $studentIds)
            ->where('excused_status', '<>', 'n_a')
            ->get(['class_record_attendance_date_id', 'class_record_student_id', 'status'])
            ->keyBy(fn ($record) => "{$record->class_record_student_id}_{$record->class_record_attendance_date_id}");

        $now = now();
        $toUpsert = [];
        $iuSyncs = []; // [global_student_id, date string] pairs to push to Homeroom after saving.

        foreach ($validated['records'] as $item) {
            $status = $item['status'] ?? null;
            $incompleteUniform = (bool) ($item['incomplete_uniform'] ?? false);
            $remarks = isset($item['remarks']) ? trim($item['remarks']) : null;
            $remarks = in_array($status, ['absent', 'tardy', 'cut_class'], true) && $remarks !== ''
                ? $remarks
                : null;

            $resolvedRecord = $resolvedRecords->get("{$item['student_id']}_{$item['date_id']}");
            abort_if(
                $resolvedRecord && $resolvedRecord->status !== $status,
                422,
                'Resolved attendance cannot be changed. Contact the Registrar if a correction is required.',
            );

            // A cell with no status AND no IU flag has no reason to exist as a row.
            if ($status === null && ! $incompleteUniform) {
                DB::table('class_record_attendance_records')
                    ->where('class_record_attendance_date_id', $item['date_id'])
                    ->where('class_record_student_id', $item['student_id'])
                    ->delete();
            } else {
                $toUpsert[] = [
                    'class_record_attendance_date_id' => $item['date_id'],
                    'class_record_student_id' => $item['student_id'],
                    'status' => $status,
                    // A manual save from the subject teacher is always an
                    // explicit override — clear this so a later Homeroom
                    // Attendance resync never clobbers it again (see
                    // SubjectAttendanceSyncService).
                    'synced_from_homeroom' => false,
                    'incomplete_uniform' => $incompleteUniform,
                    'remarks' => $remarks,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if ($incompleteUniform) {
                    $globalStudentId = $validStudents->get($item['student_id'])?->student_id;
                    $date = $validDates->get($item['date_id'])?->date;
                    if ($globalStudentId && $date) {
                        $iuSyncs[] = [$globalStudentId, $date->format('Y-m-d')];
                    }
                }
            }
        }

        if ($toUpsert) {
            DB::table('class_record_attendance_records')->upsert(
                $toUpsert,
                ['class_record_attendance_date_id', 'class_record_student_id'],
                ['status', 'synced_from_homeroom', 'incomplete_uniform', 'remarks', 'updated_at']
            );
        }

        foreach ($iuSyncs as [$globalStudentId, $dateStr]) {
            $this->subjectSync->syncIncompleteUniform($globalStudentId, $dateStr, Auth::id());
        }

        return response()->json(['message' => count($toUpsert).' record(s) saved.']);
    }

    // ── GET /class-records/{cr}/quarters/{q}/attendance/records/{record}/clinic-consultations ──

    public function clinicConsultations(
        ClassRecord $classRecord,
        int $q,
        ClassRecordAttendanceRecord $attendanceRecord,
    ): JsonResponse {
        $this->authorizeClinicExcuse($classRecord, $q, $attendanceRecord);

        $consultations = $this->clinicExcuses
            ->candidates($attendanceRecord)
            ->map(fn ($consultation) => [
                'id' => $consultation->id,
                'reference' => 'CS-'.str_pad((string) $consultation->id, 6, '0', STR_PAD_LEFT),
                'date_attended' => $consultation->date_attended?->toIso8601String(),
                'time_in' => $consultation->time_start,
                'time_out' => $consultation->time_out ?? $consultation->time_end,
                'verified_by' => $consultation->nurse?->name ?? 'School Nurse',
            ])
            ->values();

        return response()->json(['consultations' => $consultations]);
    }

    // ── POST /class-records/{cr}/quarters/{q}/attendance/records/{record}/excuse-via-clinic ──

    public function excuseViaClinic(
        Request $request,
        ClassRecord $classRecord,
        int $q,
        ClassRecordAttendanceRecord $attendanceRecord,
    ): JsonResponse {
        $this->authorizeClinicExcuse($classRecord, $q, $attendanceRecord);

        $validated = $request->validate([
            'consultation_id' => ['required', 'integer', 'exists:consultations,id'],
        ]);

        $updated = $this->clinicExcuses->excuse(
            $attendanceRecord,
            (int) $validated['consultation_id'],
            Auth::id(),
        );

        return response()->json([
            'message' => 'Cut Class marked as ECC using the verified clinic slip.',
            'excused_status' => $updated->excused_status,
            'clinic_reference' => 'CS-'.str_pad((string) $updated->clinic_consultation_id, 6, '0', STR_PAD_LEFT),
        ]);
    }

    private function authorizeClinicExcuse(
        ClassRecord $classRecord,
        int $q,
        ClassRecordAttendanceRecord $attendanceRecord,
    ): void {
        $quarter = $this->resolveQuarter($classRecord, $q);
        $attendanceRecord->loadMissing(['attendanceDate', 'student']);

        abort_unless(
            $attendanceRecord->attendanceDate?->class_record_quarter_id === $quarter->id
            && $attendanceRecord->student?->class_record_quarter_id === $quarter->id,
            404,
        );
        abort_unless(
            $classRecord->canEdit(Auth::user(), $attendanceRecord->attendanceDate->subject_id),
            403,
        );
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if($quarter->is_locked, 403, 'Quarter is locked.');
        abort_unless($attendanceRecord->status === 'cut_class', 422, 'Only a Cut Class record can be marked ECC.');
        abort_unless($attendanceRecord->excused_status === 'n_a', 422, 'This Cut Class record has already been resolved.');
    }
}
