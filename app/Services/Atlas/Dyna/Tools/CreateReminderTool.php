<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\Calendar\PersonalCalendarService;
use App\Services\Impersonation\ImpersonationService;
use Carbon\Carbon;

/** Adds a private event with an in-app reminder to the user's My Calendar. Low risk: only ever touches their own calendar. */
class CreateReminderTool implements DynaActionTool
{
    public function __construct(
        private readonly PersonalCalendarService $calendar,
        private readonly ImpersonationService $impersonation,
    ) {}

    public function name(): string { return 'create_reminder'; }

    public function description(): string
    {
        return 'Creates a reminder on the user\'s own My Calendar at a date and time, with an in-app notification a '
             . 'number of minutes before. Use it when the user asks to be reminded of something. Resolve relative '
             . 'dates ("tomorrow at 2pm") using today\'s date and send an ISO 8601 date-time in Philippine time (+08:00). '
             . 'The user confirms before anything is saved.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['title', 'starts_at'],
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'What to be reminded of (max 120 characters).'],
                'starts_at' => ['type' => 'string', 'description' => 'ISO 8601 date-time, for example 2026-11-20T14:00:00+08:00.'],
                'minutes_before' => ['type' => 'integer', 'description' => 'Minutes before the time to notify. Default 10.'],
            ],
        ];
    }

    public function risk(): string { return 'low'; }

    public function alwaysTap(): bool { return false; }

    public function execute(User $user, array $input): array
    {
        return app(DynaActionService::class)->propose($user, $this, $input);
    }

    public function preview(User $user, array $input): array
    {
        $this->guard();
        [$title, $start, $minutes] = $this->parse($input);

        return [
            'title' => 'Add a reminder to My Calendar',
            'rows' => [
                ['label' => 'Reminder', 'value' => $title],
                ['label' => 'When', 'value' => $start->locale('en-PH')->isoFormat('dddd, MMMM D, YYYY [at] h:mm A')],
                ['label' => 'Notify', 'value' => $minutes === 0 ? 'At that time' : "{$minutes} minutes before"],
            ],
            'warnings' => [],
        ];
    }

    public function commit(User $user, array $input): array
    {
        $this->guard();
        [$title, $start, $minutes] = $this->parse($input);

        $event = $this->calendar->create($user, [
            'title' => $title,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addMinutes(30),
            'all_day' => false,
            'color' => 'indigo',
            'reminders' => [['minutes_before' => $minutes, 'channels' => ['in_app']]],
        ]);

        return ['event_id' => $event->id, 'title' => $title, 'starts_at' => $start->toIso8601String()];
    }

    private function guard(): void
    {
        if ($this->impersonation->isActive(request())) {
            throw new DynaActionException('Read-only while viewing as another user.');
        }
    }

    /** @return array{0:string,1:Carbon,2:int} */
    private function parse(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new DynaActionException('Give the reminder a short title (up to 120 characters).');
        }

        try {
            $start = Carbon::parse((string) ($input['starts_at'] ?? ''))->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            throw new DynaActionException('I could not read that date and time.');
        }

        if ($start->isPast()) {
            throw new DynaActionException('That time has already passed. Pick a time in the future.');
        }

        return [$title, $start, max(0, min(43200, (int) ($input['minutes_before'] ?? 10)))];
    }
}
