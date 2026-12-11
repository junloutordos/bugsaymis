<?php

namespace App\Services\Digest\Blocks;

use App\Models\User;
use App\Services\Digest\DigestPeriod;
use App\Services\PersonalDashboardService;
use Carbon\Carbon;

/** The person's own upcoming events and due dates for the next stretch (length depends on the cadence). */
class CalendarBlock implements DigestBlock
{
    private const WINDOW_DAYS = ['daily' => 2, 'weekly' => 7];
    private const DEFAULT_WINDOW_DAYS = 30;

    public function key(): string { return 'calendar'; }

    public function label(): string { return 'Coming up'; }

    public function view(): string { return 'emails.digest.blocks.calendar'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        // The morning briefing is about the day it arrives, even when it is reopened later in the browser.
        $start = $typeKey === 'daily'
            ? Carbon::parse($period->arrivalDay()->toDateString())
            : Carbon::now()->startOfDay();
        $end = $start->copy()->addDays(self::WINDOW_DAYS[$typeKey] ?? self::DEFAULT_WINDOW_DAYS);

        $events = collect(app(PersonalDashboardService::class)->calendarEvents($user, $start, $end))
            ->filter(fn ($e) => empty($e['muted']) && (Carbon::parse($e['start'])->gte($start)
                // Event end dates are exclusive, so this is something still running on the first day.
                || ($typeKey === 'daily' && ! empty($e['end']) && Carbon::parse($e['end'])->gt($start))))
            ->sortBy('start')
            ->values();

        if ($events->isEmpty()) {
            return null;
        }

        $row = fn ($e) => [
            'title' => $e['title'],
            'meta' => Carbon::parse($e['start'])->format('D j M'),
            'url' => $e['url'] ?: route('dashboard'),
        ];

        $data = [
            'count' => $events->count(),
            'items' => $events->take(5)->map($row)->all(),
            'cta_url' => route('dashboard'),
        ];

        if ($typeKey === 'daily') {
            [$today, $later] = $events->partition(fn ($e) => Carbon::parse($e['start'])->lte($start));
            $data['today_count'] = $today->count();
            $data['groups'] = collect(['Today' => $today, 'Next two days' => $later])
                ->filter->isNotEmpty()
                ->map(fn ($rows, $label) => ['label' => $label, 'items' => $rows->take(5)->map($row)->values()->all()])
                ->values()->all();
        }

        return $data;
    }
}
