<?php

namespace App\Console\Commands\TeacherAttendance;

use App\Models\FacultyLoading\TeacherTapLog;
use App\Services\TeacherAttendanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BackCreditTaps extends Command
{
    protected $signature = 'teacher-attendance:back-credit
        {--user= : Teacher user id (required)}
        {--from= : Earliest tap date, Y-m-d (required)}
        {--apply : Write the credits (default is a dry run)}';

    protected $description = 'Credit a teacher\'s refused (no_match) taps to the class that was running at tap time, regardless of room — for taps lost to wrong/missing rooms in Faculty Loading. Dry run unless --apply; --apply backs the rows up to S3 first.';

    public function handle(TeacherAttendanceService $service): int
    {
        if (! $this->option('user') || ! $this->option('from')) {
            $this->error('--user and --from are required.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $plans = [];
        $credited = [];

        $taps = TeacherTapLog::where('user_id', (int) $this->option('user'))
            ->where('status', 'no_match')
            ->whereNull('class_schedule_id')
            ->whereDate('tapped_at', '>=', $this->option('from'))
            ->where(fn ($q) => $q->whereNull('location_status')->orWhere('location_status', 'ok'))
            ->orderBy('tapped_at')
            ->get();

        foreach ($taps as $tap) {
            $plan = $service->planBackCredit($tap);
            if (! $plan) {
                continue;
            }

            // Several retries of one failed tap credit the class once (the earliest).
            $key = $tap->tapped_at->toDateString().'|'.$plan['schedule']->id;
            if (isset($credited[$key])) {
                continue;
            }
            $credited[$key] = true;

            $plans[] = [$tap, $plan];
            $this->line(sprintf(
                'Tap #%d %s -> schedule #%d (%s %s, %s) as %s%s',
                $tap->id,
                $tap->tapped_at->format('Y-m-d H:i'),
                $plan['schedule']->id,
                $plan['schedule']->subject?->name,
                $plan['schedule']->start_time,
                $plan['schedule']->section?->sectionname,
                $plan['status'],
                $plan['late_minutes'] > 0 ? " ({$plan['late_minutes']} min after start)" : '',
            ));
        }

        $this->info(count($plans).' tap(s) '.($apply ? 'to credit.' : 'would be credited (dry run — pass --apply).'));

        if ($apply && $plans) {
            $key = 'backups/teacher-tap-backcredit-'.now()->format('Ymd-His').'.json';
            Storage::disk('s3')->put($key, json_encode(array_map(
                fn ($p) => $p[0]->only(['id', 'class_schedule_id', 'class_schedule_day_adjustment_id', 'status', 'is_late', 'late_minutes']),
                $plans,
            )));
            $this->info("Backup written to s3://{$key}");

            DB::transaction(function () use ($plans) {
                foreach ($plans as [$tap, $plan]) {
                    $tap->update([
                        'class_schedule_id' => $plan['schedule']->id,
                        'class_schedule_day_adjustment_id' => $plan['schedule']->day_adjustment_id,
                        'status' => $plan['status'],
                        'is_late' => $plan['status'] === 'late',
                        'late_minutes' => $plan['late_minutes'],
                    ]);
                }
            });
        }

        return self::SUCCESS;
    }
}
