<?php

namespace App\Services\HR;

use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveType;
use Illuminate\Validation\ValidationException;

/**
 * Wellness Leave and emergency filings pick their reason from a fixed list, so nobody types health or other
 * sensitive details. Every other filing keeps its typed reason.
 */
class LeaveReasonOptions
{
    public const URGENT = [
        'mental_distress' => 'Sudden mental or emotional distress requiring immediate time away from work or urgent professional support.',
        'work_exhaustion' => 'An acute episode of work-related stress or exhaustion that requires immediate rest or recovery.',
        'physical_health' => 'Physical health concerns requiring immediate medical attention or rest, such as sudden illness, severe pain, dizziness, or other symptoms that make it unsafe to continue working.',
        'personal_crisis' => 'Bereavement, a calamity, or another unexpected personal crisis that creates an immediate need for wellness-related leave.',
        'urgent_appointment' => 'An urgent, unscheduled appointment for mental health care or other wellness support that cannot reasonably be deferred.',
    ];

    public const PLANNED = [
        'planned_wellness' => 'Planned wellness day',
    ];

    /** The boxes this filing must pick from, or null when the reason is typed. */
    public function options(LeaveType $type, bool $urgent): ?array
    {
        if ($urgent) {
            return self::URGENT;
        }

        return $type->code === 'WL' ? self::PLANNED : null;
    }

    /**
     * Whether an edit that leaves type and dates alone still needs the urgent list. A Wellness Leave filed on
     * or after its first day before the emergency box existed counts as urgent.
     */
    public function isUrgentAsFiled(LeaveApplication $leave): bool
    {
        if ($leave->emergency_declared) {
            return true;
        }
        $filed = $leave->filed_at ?? $leave->created_at;

        return $leave->leaveType?->code === 'WL' && $filed
            && $filed->copy()->timezone(config('app.timezone'))->toDateString() >= ($leave->leaveDates()[0] ?? '9999-12-31');
    }

    /**
     * The reason to store. Text typed on a tick-box filing is discarded.
     *
     * @return array{reason: string, reason_codes: ?array<int,string>}
     */
    public function resolve(LeaveType $type, bool $urgent, array $data): array
    {
        $options = $this->options($type, $urgent);

        if ($options === null) {
            validator($data, ['reason' => 'required|string|min:10|max:1000'])->validate();

            return ['reason' => $data['reason'], 'reason_codes' => null];
        }

        $errors = [];
        // Kept in list order, whatever order they were ticked in.
        $codes = array_values(array_intersect(array_keys($options), $data['reason_codes'] ?? []));
        if ($codes === []) {
            $errors['reason_codes'] = 'Tick the reason that applies to you.';
        }

        // CS Form 6 asks for the illness, so an emergency Sick Leave must still name it.
        if ($urgent && $type->code === 'SL') {
            if (! in_array($data['leave_details'] ?? null, ['in_hospital', 'out_patient'], true)) {
                $errors['leave_details'] = 'Choose in hospital or out patient.';
            }
            if (trim((string) ($data['leave_details_specify'] ?? '')) === '') {
                $errors['leave_details_specify'] = 'Specify the illness.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['reason' => implode(' ', array_map(fn ($c) => $options[$c], $codes)), 'reason_codes' => $codes];
    }
}
