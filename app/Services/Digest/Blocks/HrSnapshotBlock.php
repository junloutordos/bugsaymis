<?php

namespace App\Services\Digest\Blocks;

use App\Models\HR\DtrSubmission;
use App\Models\HR\LeaveCredit;
use App\Models\User;
use App\Services\Digest\DigestPeriod;
use Carbon\Carbon;

/** The person's own leave balance and latest DTR submission. Never reads leave reasons or any other person's data. */
class HrSnapshotBlock implements DigestBlock
{
    public function key(): string { return 'hr_snapshot'; }

    public function label(): string { return 'Your leave and DTR'; }

    public function view(): string { return 'emails.digest.blocks.hr_snapshot'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        $balances = LeaveCredit::with('leaveType:id,name')
            ->where('user_id', $user->id)->where('year', now()->year)
            ->get()
            ->filter(fn ($c) => $c->leaveType && (float) $c->balance > 0)
            ->sortByDesc(fn ($c) => (float) $c->balance)
            ->take(3)
            ->map(fn ($c) => $c->leaveType->name.': '.$this->days((float) $c->balance));

        $latest = DtrSubmission::where('user_id', $user->id)->orderByDesc('date_to')->first();

        if ($balances->isEmpty() && ! $latest) {
            return null;
        }

        return [
            'leave_balance_note' => $balances->isEmpty() ? null : $balances->implode(' · '),
            'dtr_status' => $latest
                ? ucfirst($latest->status).' · '.Carbon::parse($latest->date_from)->format('j M').' – '.Carbon::parse($latest->date_to)->format('j M Y')
                : null,
            'cta_url' => route('hr.leave.index'),
        ];
    }

    private function days(float $n): string
    {
        $text = rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

        return $text.' '.($text === '1' ? 'day' : 'days');
    }
}
