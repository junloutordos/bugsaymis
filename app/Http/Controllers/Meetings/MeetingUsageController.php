<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Models\User;
use App\Services\Meetings\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MeetingUsageController extends Controller
{
    public function index(Request $request, MeetingQuotaService $quota)
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month'))
            ? Carbon::createFromFormat('Y-m-d', $request->query('month').'-01')
            : now();
        $month = $month->startOfMonth();
        $s = MeetingSetting::current();
        $used = $quota->usedInMonth(null, $month);
        $rate = config('meetings.usd_per_minute') * config('meetings.php_per_usd');

        $rows = Meeting::where('charged_minutes', '>', 0)
            ->whereBetween('transcribe_started_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->selectRaw('organizer_id, SUM(charged_minutes) as minutes, COUNT(*) as meetings')
            ->groupBy('organizer_id')->orderByDesc('minutes')->get();
        $names = User::whereIn('id', $rows->pluck('organizer_id'))->pluck('name', 'id');

        $history = collect(range(5, 0))->map(fn ($back) => [
            'period' => now()->startOfMonth()->subMonthsNoOverflow($back)->format('Y-m'),
            'minutes' => $quota->usedInMonth(null, now()->startOfMonth()->subMonthsNoOverflow($back)),
        ])->values();

        $canManage = $request->user()->hasPermission('meetings.settings.manage');

        return Inertia::render('Meetings/Usage', [
            'period' => $month->format('Y-m'),
            'periods' => $history->pluck('period')->reverse()->values(),
            'cap' => $s->campus_monthly_minutes,
            'used' => $used,
            'percent' => $s->campus_monthly_minutes > 0 ? (int) round($used * 100 / $s->campus_monthly_minutes) : 0,
            'rows' => $rows->map(fn ($r) => [
                'user_id' => $r->organizer_id,
                'name' => $names[$r->organizer_id] ?? 'Unknown',
                'minutes' => (int) $r->minutes,
                'meetings' => (int) $r->meetings,
                'cost_php' => (int) round($r->minutes * $rate),
            ])->values(),
            'history' => $history,
            'can_manage' => $canManage,
            'settings' => $canManage ? $s->only(['campus_monthly_minutes', 'user_monthly_minutes', 'per_meeting_max_minutes', 'auto_transcribe_max_minutes', 'pending_purge_days', 'idle_minutes']) : null,
            'rates' => ['usd_per_minute' => config('meetings.usd_per_minute'), 'php_per_usd' => config('meetings.php_per_usd')],
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'campus_monthly_minutes' => 'required|integer|min:60|max:100000',
            'user_monthly_minutes' => 'required|integer|min:10|max:10000',
            'per_meeting_max_minutes' => 'required|integer|min:10|max:'.config('meetings.hard_max_minutes'),
            'auto_transcribe_max_minutes' => 'required|integer|min:5|lte:per_meeting_max_minutes',
            'pending_purge_days' => 'required|integer|min:1|max:60',
            'idle_minutes' => 'required|integer|min:5|max:120',
        ]);

        MeetingSetting::current()->update($data);

        return back()->with('success', 'Meeting limits saved.');
    }
}
