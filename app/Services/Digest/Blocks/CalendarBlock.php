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
        $start = Carbon::now()->startOfDay();
        $end = $start->copy()->addDays(self::WINDOW_DAYS[$typeKey] ?? self::DEFAULT_WINDOW_DAYS);

        $events = collect(app(PersonalDashboardService::class)->calendarEvents($user, $start, $end))
            ->filter(fn ($e) => empty($e['muted']) && Carbon::parse($e['start'])->gte($start))
            ->sortBy('start')
            ->values();

        if ($events->isEmpty()) {
            return null;
        }

        return [
            'count' => $events->count(),
            'items' => $events->take(5)->map(fn ($e) => [
                'title' => $e['title'],
                'meta' => Carbon::parse($e['start'])->format('D j M'),
                'url' => $e['url'] ?: route('dashboard'),
            ])->all(),
            'cta_url' => route('dashboard'),
        ];
    }
}
