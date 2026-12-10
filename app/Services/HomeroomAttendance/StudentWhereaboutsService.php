<?php

namespace App\Services\HomeroomAttendance;

use App\Models\Consultation;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\GuidanceConsultation;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\StudentAttendance\StudentAttendanceLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only "where was my student today" board for a homeroom adviser. It only stitches together records other
 * modules already keep — gate scans, the adviser's whole-day log, each subject teacher's period attendance, clinic
 * visits, Guidance appointments and Class Admission Slips. It never writes, and it never sets Excused/Unexcused
 * (that stays the Registrar's slip).
 */
class StudentWhereaboutsService
{
    /** Why a student is out of class, shown beside an absent/cut period. */
    private const SUBJECT_LABEL = [
        'present' => 'Present', 'absent' => 'Absent', 'tardy' => 'Tardy', 'cut_class' => 'Cut class',
    ];

    public function __construct(private RosterService $roster) {}

    /**
     * @param  Collection<int,\App\Models\Student>  $students
     * @return list<array<string,mixed>> one entry per student, in the roster's order
     */
    public function forDay(Collection $students, int $sectionId, int $schoolYearId, string $date): array
    {
        $ids = $students->pluck('id')->map(fn ($i) => (int) $i)->all();
        if ($ids === []) {
            return [];
        }

        $gate = $this->gate($ids, $date);
        $homeroom = $this->homeroom($ids, $sectionId, $date);
        $periods = $this->periods($ids, $schoolYearId, $date);
        $clinic = $this->clinic($ids, $date);
        $guidance = $this->guidance($ids, $date);
        $slips = $this->slips($ids, $date);
        $events = $this->events($ids, $sectionId, $date);

        return $students->map(function ($student) use ($gate, $homeroom, $periods, $clinic, $guidance, $slips, $events) {
            $id = (int) $student->id;
            $rows = $periods[$id] ?? [];
            $alerts = [];
            $hr = $homeroom[$id] ?? null;

            // Present at homeroom but absent/cut in a period is the signal an adviser most needs.
            // A student present at an activity that day is expected to miss the classes that clashed with it.
            $atActivity = collect($events[$id] ?? [])->contains(fn ($e) => $e['kind'] === 'activity' && $e['attended'] && ! ($e['is_leap'] ?? false));
            foreach ($rows as $r) {
                if (! $atActivity && in_array($r['status'], ['absent', 'cut_class'], true) && $hr && in_array($hr['status'], ['present', 'tardy'], true)) {
                    $alerts[] = "{$r['subject']}: {$r['status_label']} though present at homeroom";
                }
            }
            if (! ($gate[$id]['in'] ?? null) && $hr && in_array($hr['status'], ['present', 'tardy'], true)) {
                $alerts[] = 'Marked present at homeroom but no gate scan was recorded';
            }

            return [
                'student_id' => $id,
                'name' => trim("{$student->lastname}, {$student->firstname} {$student->middlename}"),
                'sex' => $student->sex,
                'gate' => $gate[$id] ?? ['in' => null, 'out' => null, 'scans' => []],
                'homeroom' => $hr,
                'events' => $events[$id] ?? [],
                'periods' => $rows,
                'clinic' => $clinic[$id] ?? [],
                'guidance' => $guidance[$id] ?? [],
                'slips' => $slips[$id] ?? [],
                'alerts' => $alerts,
            ];
        })->values()->all();
    }

    /** @return array<int,array{in:?string,out:?string,scans:list<array{type:string,time:string,gate:?string}>}> */
    private function gate(array $ids, string $date): array
    {
        $logs = StudentAttendanceLog::whereIn('student_id', $ids)
            ->whereBetween('scan_time', ["{$date} 00:00:00", "{$date} 23:59:59"])
            ->orderBy('scan_time')->get(['student_id', 'scan_time', 'type', 'gate_location']);

        $out = [];
        foreach ($logs->groupBy('student_id') as $sid => $rows) {
            $in = $rows->firstWhere('type', 'in');
            $last = $rows->where('type', 'out')->last();
            $out[(int) $sid] = [
                'in' => $in?->scan_time->format('g:i A'),
                'out' => $last?->scan_time->format('g:i A'),
                'scans' => $rows->map(fn ($l) => ['type' => $l->type, 'time' => $l->scan_time->format('g:i A'), 'gate' => $l->gate_location])->values()->all(),
            ];
        }

        return $out;
    }

    private function homeroom(array $ids, int $sectionId, string $date): array
    {
        return DB::table('homeroom_attendance_records as r')
            ->join('homeroom_attendance_dates as d', 'd.id', '=', 'r.homeroom_attendance_date_id')
            ->where('d.section_id', $sectionId)->where('d.date', $date)->whereIn('r.student_id', $ids)
            ->get(['r.student_id', 'r.status', 'r.excused_status', 'r.remarks'])
            ->mapWithKeys(fn ($r) => [(int) $r->student_id => [
                'status' => $r->status, 'excused' => $r->excused_status, 'remarks' => $r->remarks,
            ]])->all();
    }

    /**
     * Flag Ceremony / Retreat and Activity attendance for the day, per student. Context only: these cover part of
     * the day and never replace the adviser's whole-day homeroom status.
     *
     * @return array<int, list<array{kind:string,label:string,status:string,detail:?string,attended:bool}>>
     */
    private function events(array $ids, int $sectionId, string $date): array
    {
        $out = [];

        $flags = FlagAttendanceRecord::whereIn('student_id', $ids)
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId)->where('date', $date))
            ->with('attendanceDate:id,event_type')
            ->get();
        foreach ($flags as $r) {
            $out[(int) $r->student_id][] = [
                'kind' => 'flag',
                'label' => AdmissionSlip::FLAG_EVENT_LABELS[$r->attendanceDate->event_type] ?? 'Flag',
                'status' => $r->status,
                'detail' => $r->admission_slip_id !== null || $r->admission_slip_closure_id !== null ? 'slip issued' : null,
                'attended' => $r->status !== 'absent',
            ];
        }

        $activities = ActivityRecord::whereIn('student_id', $ids)
            ->whereHas('activityLog', fn ($q) => $q->where('section_id', $sectionId)->where('activity_date', $date))
            ->with('activityLog')
            ->get();
        foreach ($activities as $r) {
            $held = collect(['am' => 'AM', 'pm' => 'PM'])->filter(fn ($l, $half) => $r->activityLog->heldSession($half));
            $missed = $held->filter(fn ($l, $half) => $r->{$half.'_status'} === 'absent');
            $out[(int) $r->student_id][] = [
                'kind' => 'activity',
                'is_leap' => $r->activityLog->is_leap,
                'label' => $r->activityLog->title,
                'status' => $missed->isNotEmpty() ? 'absent' : 'present',
                'detail' => $missed->isNotEmpty() ? 'absent '.$missed->implode(' + ') : ($r->activityLog->is_off_campus ? 'off campus' : null),
                'attended' => $missed->count() < $held->count(),
            ];
        }

        return $out;
    }

    /** One row per subject period the teacher recorded for the student that day, with the scheduled time when known. */
    private function periods(array $ids, int $schoolYearId, string $date): array
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->leftJoin('subjects as s', 's.id', '=', DB::raw('COALESCE(cad.subject_id, cr.subject_id)'))
            ->leftJoin('users as u', 'u.id', '=', 'cr.teacher_id')
            ->where('cr.school_year_id', $schoolYearId)->where('cad.date', $date)->whereIn('crs.student_id', $ids)
            ->get(['crs.student_id', 'car.status', 'car.excused_status', 'car.clinic_consultation_id', 'car.admission_slip_id', 'car.admission_slip_closure_id',
                'car.remarks', 'cr.section_id', 'cr.subject_id as cr_subject', 'cad.subject_id as cad_subject', 's.name as subject', 'u.name as teacher']);

        $day = Carbon::parse($date)->format('l');
        $times = [];
        foreach ($rows->pluck('section_id')->unique() as $sec) {
            ClassSchedule::classes()->active()->where('session_type', 'regular')->where('section_id', $sec)->where('day_of_week', $day)
                ->where('school_year_id', $schoolYearId)->get(['subject_id', 'start_time', 'end_time'])
                ->each(function ($c) use (&$times, $sec) {
                    $times[$sec][$c->subject_id] = [$c->start_time, $c->end_time];
                });
        }

        $out = [];
        foreach ($rows as $r) {
            $slot = $times[$r->section_id][$r->cad_subject ?? $r->cr_subject] ?? null;
            $out[(int) $r->student_id][] = [
                'subject' => $r->subject ?? 'Subject',
                'teacher' => $r->teacher,
                'start' => $slot ? Carbon::parse($slot[0])->format('g:i A') : null,
                'end' => $slot ? Carbon::parse($slot[1])->format('g:i A') : null,
                'sort' => $slot[0] ?? '99:99',
                'status' => $r->status,
                'status_label' => self::SUBJECT_LABEL[$r->status] ?? ucfirst(str_replace('_', ' ', (string) $r->status)),
                'excused' => $r->excused_status,
                'via_clinic' => $r->clinic_consultation_id !== null,
                'via_slip' => $r->admission_slip_id !== null || $r->admission_slip_closure_id !== null,
                'remarks' => $r->remarks,
            ];
        }
        foreach ($out as &$list) {
            usort($list, fn ($a, $b) => strcmp($a['sort'], $b['sort']));
        }

        return $out;
    }

    private function clinic(array $ids, string $date): array
    {
        return Consultation::with('nurse:id,name')->whereIn('student_id', $ids)->whereDate('date_attended', $date)
            ->orderBy('date_attended')->get()
            ->groupBy('student_id')->map(fn ($g) => $g->map(fn ($c) => [
                'time' => $c->date_attended?->format('g:i A'),
                'time_out' => $c->time_out,
                'status' => $c->status,
                'reason' => $c->reason,
                'disposition' => $c->disposition,
                'action_taken' => $c->action_taken,
                'medicine_given' => $c->medicine_given,
                'notes' => $c->notes,
                'vitals' => array_filter([
                    'Temp' => $c->temperature, 'BP' => $c->blood_pressure, 'Pulse' => $c->pulse_rate, 'O2' => $c->oxygen,
                ], fn ($v) => $v !== null && $v !== ''),
                'nurse' => $c->nurse?->name,
            ])->values()->all())->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    /**
     * Guidance appointments/referrals. `requestor_id` is polymorphic: a student id for 'referred' (adviser referral) and
     * 'student' (kiosk) rows, a users.id for staff's own consultations — so it is only trusted for those two types,
     * otherwise a staff member's row could surface on an unrelated student's board.
     */
    private function guidance(array $ids, string $date): array
    {
        return GuidanceConsultation::whereIn('requestor_id', $ids)->whereIn('consultation_type', ['referred', 'student'])
            ->where(fn ($q) => $q->whereDate('date_time_assigned', $date)
                ->orWhere(fn ($q2) => $q2->whereNull('date_time_assigned')->whereDate('date_time_preferred', $date)))
            ->get()
            ->groupBy('requestor_id')->map(fn ($g) => $g->map(fn ($c) => [
                'time' => ($c->date_time_assigned ?? $c->date_time_preferred)?->format('g:i A'),
                'status' => $c->status,
                'type' => $c->consultation_type,
                'concern' => $c->concern,
                'referral_category' => $c->referral_category,
                'behavior_spotted' => $c->behavior_spotted,
                'brief_description' => $c->brief_description ?? $c->description,
                'intervention' => $c->intervention,
            ])->values()->all())->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    private function slips(array $ids, string $date): array
    {
        return AdmissionSlip::whereIn('student_id', $ids)->whereDate('infraction_date', $date)->get()
            ->groupBy('student_id')->map(fn ($g) => $g->map(fn ($s) => [
                'type' => $s->infraction_type, 'excused' => $s->excused_status, 'reason' => $s->reason,
            ])->values()->all())->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }
}
