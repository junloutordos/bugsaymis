<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveCreditService;
use Carbon\Carbon;

/**
 * Checks a leave request against the user's credits and opens the normal leave form pre-filled. It never files
 * anything: filing carries the signer's PIN, which only the person types, in the standard dialog.
 */
class PrepareLeaveApplicationTool implements DynaTool
{
    public function __construct(private readonly LeaveCreditService $credits) {}

    public function name(): string { return 'prepare_leave_application'; }

    public function description(): string
    {
        return 'Prepares a leave application for the user: checks the leave type and dates against their credits and '
             . 'opens the Leave form pre-filled. The user reviews, signs with their PIN and submits it themselves; '
             . 'this tool never files anything. Use it when the user wants to file a leave. Needs the leave type code '
             . '(for example VL, SL) and the dates (YYYY-MM-DD).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['leave_type', 'dates'],
            'properties' => [
                'leave_type' => ['type' => 'string', 'description' => 'Leave type code such as VL or SL.'],
                'dates' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Each day of leave as YYYY-MM-DD.'],
                'reason' => ['type' => 'string', 'description' => 'The reason for the leave (required to file, at least 10 characters). Never ask for or send a reason for Wellness Leave or an emergency filing: the form has tick boxes for those.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $type = LeaveType::where('is_active', true)->where('code', strtoupper(trim((string) ($input['leave_type'] ?? ''))))->first();
        if (! $type) {
            return ['error' => 'I could not find that leave type. Ask for the leave type by its code, such as VL or SL.'];
        }

        $dates = [];
        foreach ((array) ($input['dates'] ?? []) as $d) {
            try {
                $dates[] = Carbon::createFromFormat('Y-m-d', (string) $d)->toDateString();
            } catch (\Throwable) {
                return ['error' => "I could not read the date \"{$d}\". Use YYYY-MM-DD."];
            }
        }
        $dates = array_values(array_unique($dates));
        sort($dates);
        if (! $dates) {
            return ['error' => 'Tell me which dates the leave covers.'];
        }

        $days = (int) app(\App\Services\HR\LeaveDayCounter::class)->count($dates, $type);
        $notes = [];

        $filing = app(\App\Services\HR\LeaveFilingRules::class)->evaluate($type, $dates);
        if ($filing['blocked'] || $filing['needs_ack'] || $filing['flag']) {
            $notes[] = $filing['message'];
        }
        // Wellness and emergency reasons are ticked on the form, so nothing typed is carried over.
        $ticked = $type->code === 'WL' || $filing['show_emergency'];
        $notes[] = $ticked
            ? 'Tick the reason that applies on the form. Do not ask for details.'
            : 'A reason of at least 10 characters is required to file.';

        if ($this->credits->isCos($user)) {
            $notes[] = 'Contract-of-service employees file without pay; no credits are deducted.';
        } elseif ($type->is_deductible) {
            $balance = $this->credits->getEmployeeLeaveBalance($user->id, now()->year)[$type->code]['balance'] ?? 0;
            $notes[] = "Your {$type->code} balance is {$balance} day(s) for this year.";
            if ($days > $balance) {
                $notes[] = 'Days beyond your balance are treated as Leave Without Pay.';
            }
        }

        $query = array_filter([
            'dyna_type' => $type->code,
            'dyna_dates' => implode(',', $dates),
            'dyna_reason' => $ticked ? null : (trim((string) ($input['reason'] ?? '')) ?: null),
        ]);

        return [
            'leave_type' => $type->name ?? $type->code,
            'working_days' => $days,
            'notes' => $notes,
            'navigate' => ['url' => route('hr.leave.create').'?'.http_build_query($query), 'label' => 'Leave application form'],
            'next_step' => 'The form opens pre-filled. The user reviews, signs with their PIN and submits it.',
        ];
    }
}
