<?php

namespace App\Console\Commands\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\ClassRecord\CharacterRatingService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** CIM 4.6 §3.4.2.3 — nudge subject teachers to finish the quarter's Character Rating (SWR-2026-0006). */
class SendCharacterRatingReminders extends Command
{
    public const LEAD_DAYS = 7;       // start reminding this many days before the quarter ends
    public const EVERY_DAYS = 3;

    protected $signature = 'class-records:send-character-rating-reminders';

    protected $description = 'Remind teachers whose Character Rating is not complete as the quarter ends (one bell per teacher per quarter).';

    public function handle(CharacterRatingService $ratings): int
    {
        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy) {
            return self::SUCCESS;
        }

        $quarters = SchoolYearQuarter::where('school_year_id', $sy->id)->whereNotNull('end_date')
            ->whereDate('end_date', '<=', now()->addDays(self::LEAD_DAYS)->toDateString())->pluck('quarter');
        if ($quarters->isEmpty()) {
            return self::SUCCESS;
        }

        $records = ClassRecord::active()->where('school_year_id', $sy->id)->with('coTeachers')->get();

        foreach ($quarters as $quarter) {
            $perTeacher = [];
            foreach ($records as $record) {
                $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
                if (! $q || $q->is_locked) {
                    continue;      // submitted quarters were already gated on completion
                }
                foreach ($ratings->board($record, $q) as $b) {
                    if ($b['status'] !== 'complete' && $b['total'] > 0) {
                        $perTeacher[$b['rater_id']] = ($perTeacher[$b['rater_id']] ?? 0) + 1;
                    }
                }
            }

            foreach ($perTeacher as $teacherId => $count) {
                $key = "class-records.remind.character.{$teacherId}.{$sy->id}.{$quarter}";
                $last = Cache::get($key);
                if ($last && Carbon::parse($last)->gt(now()->subDays(self::EVERY_DAYS))) {
                    continue;
                }
                $teacher = User::find($teacherId);
                if (! $teacher || $teacher->status === 'inactive') {
                    continue;
                }
                NotificationService::notifyUser(
                    $teacher, 'Class Record', "Quarter {$quarter} character rating", 'Character Rating reminder',
                    route('class-records.page.index'),
                    "{$count} class record".($count === 1 ? '' : 's')." still need your Quarter {$quarter} Character Rating marked complete — it is required before the quarter can be submitted.",
                );
                Cache::put($key, now()->toISOString(), now()->addDays(30));
            }
        }

        return self::SUCCESS;
    }
}
