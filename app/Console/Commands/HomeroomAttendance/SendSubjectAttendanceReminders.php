<?php

namespace App\Console\Commands\HomeroomAttendance;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\HomeroomAttendance\ComplianceReminderService;
use Illuminate\Console\Command;

class SendSubjectAttendanceReminders extends Command
{
    protected $signature = 'homeroom:send-attendance-reminders {--dry : List who would be reminded without sending anything}';

    protected $description = 'Daily 5 PM reminder to subject teachers who have not logged Class Record attendance, with escalation to advisers/coordinators';

    public function handle(ComplianceReminderService $service): int
    {
        $sy = SchoolYear::where('is_current', true)->first();
        $term = $sy ? AcademicTerm::where('school_year_id', $sy->id)->where('is_current', true)->first() : null;
        if (! $sy || ! $term) {
            $this->warn('No current school year / academic term.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry');
        $result = $service->run($sy, $term, $dry);

        if ($result['skipped']) {
            $this->info('Skipped: '.$result['skipped']);

            return self::SUCCESS;
        }

        foreach ($result['teachers'] as $t) {
            $this->line(sprintf('%s %s — %d missing across %d section(s)', $dry ? '[dry]' : 'reminded', $t['teacher'], $t['missing'], $t['sections']));
        }
        foreach ($result['escalations'] as $e) {
            $this->line(sprintf('%s escalate: %s', $dry ? '[dry]' : 'sent', $e['line']));
        }
        $this->info(sprintf('%d teacher reminder(s), %d escalation(s)%s.', count($result['teachers']), count($result['escalations']), $dry ? ' (dry run, nothing sent)' : ''));

        return self::SUCCESS;
    }
}
