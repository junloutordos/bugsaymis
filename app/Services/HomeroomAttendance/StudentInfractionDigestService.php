<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\HomeroomAttendance\StudentInfractionNotice;
use App\Models\Registrar\StudentEnrollment;
use App\Services\SchoolCalendarService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * End-of-day digest + morning reminder telling students they have attendance
 * items that need a Class Admission Slip. A digest (not a per-save push) so a
 * teacher correcting a mark within the day never notifies the student.
 */
class StudentInfractionDigestService
{
    public const REMINDER_WINDOW_DAYS = 14;

    public function __construct(
        private AdmissionSlipService $slips,
        private StudentPushService $push,
        private SchoolCalendarService $calendar,
    ) {
    }

    /** @return array{students:int, pushed:int, no_token:int} */
    public function run(bool $morning, ?Carbon $now = null): array
    {
        $now ??= now();
        $result = ['students' => 0, 'pushed' => 0, 'no_token' => 0];

        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy || ! $this->calendar->isSchoolDay($now->toDateString())) {
            return $result;
        }

        StudentEnrollment::where('school_year_id', $sy->id)->where('status', 'enrolled')
            ->pluck('student_id')->unique()
            ->each(function (int $studentId) use ($morning, $now, &$result) {
                $items = $this->itemsToTell($studentId, $morning, $now);
                if ($items->isEmpty()) {
                    return;
                }

                $result['students']++;
                $count = $items->count();
                $sent = $this->push->send(
                    $studentId,
                    'Class Admission Slip needed',
                    $morning
                        ? "Reminder: you still have {$count} attendance item(s) that need a Class Admission Slip."
                        : "You have {$count} attendance item(s) that need a Class Admission Slip.",
                    ['type' => 'admission_slip_needed'],
                );

                if (! $sent) {
                    $result['no_token']++;

                    return;
                }

                $result['pushed']++;
                if (! $morning) {
                    foreach ($items as $item) {
                        StudentInfractionNotice::firstOrCreate(
                            ['student_id' => $studentId, 'item_key' => $item['item_key']],
                            ['notified_at' => $now],
                        );
                    }
                }
            });

        return $result;
    }

    private function itemsToTell(int $studentId, bool $morning, Carbon $now): Collection
    {
        $items = $this->slips->pendingForStudent($studentId);

        if ($morning) {
            $cutoff = $now->copy()->subDays(self::REMINDER_WINDOW_DAYS)->toDateString();

            return $items->filter(fn ($i) => $i['request_status'] === null && $i['date'] >= $cutoff)->values();
        }

        $known = StudentInfractionNotice::where('student_id', $studentId)->pluck('item_key')->all();

        return $items->reject(fn ($i) => in_array($i['item_key'], $known, true))->values();
    }
}
