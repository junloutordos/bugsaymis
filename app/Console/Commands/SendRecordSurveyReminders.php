<?php

namespace App\Console\Commands;

use App\Models\RequestCenter\RecordRequest;
use App\Services\RequestCenter\Notifier;
use App\Services\RequestCenter\SurveyRecorder;
use Illuminate\Console\Command;

/** One reminder to rate a released request, three days on. Older releases are left alone. */
class SendRecordSurveyReminders extends Command
{
    protected $signature = 'rc:survey-reminders';

    protected $description = 'Remind requesters once to rate a released record request';

    public function handle(Notifier $notifier, SurveyRecorder $surveys): int
    {
        RecordRequest::where('status', 'released')->whereNull('survey_reminded_at')->whereNotNull('email')
            ->whereBetween('released_at', [now()->subDays(14), now()->subDays(3)])
            ->each(function (RecordRequest $request) use ($notifier, $surveys) {
                if ($surveys->answered($request)) {
                    return;
                }
                $request->update(['survey_reminded_at' => now()]); // first, so it is never sent twice
                $notifier->requester($request, 'survey');
            });

        return self::SUCCESS;
    }
}
