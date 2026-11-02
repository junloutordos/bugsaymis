<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollSignatorySlot;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use InvalidArgumentException;

/** Who holds each certification slot, resolved by position / role / named user with an acting override. */
class PayrollSignatoryService
{
    public function holder(PayrollSignatorySlot $slot, Carbon $on): ?User
    {
        $day = $on->toDateString();
        if ($slot->acting_user_id
            && (! $slot->acting_from || $slot->acting_from->toDateString() <= $day)
            && (! $slot->acting_to || $slot->acting_to->toDateString() >= $day)) {
            $acting = User::where('id', $slot->acting_user_id)->where('status', '<>', 'inactive')->first();
            if ($acting) {
                return $acting;
            }
        }

        $active = User::where('status', '<>', 'inactive');

        return match ($slot->resolver) {
            'position' => $active
                ->whereRaw('LOWER(TRIM(position)) = ?', [mb_strtolower(trim($slot->resolver_value))])
                ->orderByRaw("CASE WHEN emp_category LIKE 'Plantilla%' THEN 0 ELSE 1 END")->orderBy('id')->first(),
            'role' => $active->whereHas('roles', fn ($r) => $r->where('name', $slot->resolver_value))->orderBy('id')->first(),
            'user' => $active->where('id', (int) $slot->resolver_value)->first(),
            default => null,
        };
    }

    /** @return array<int,array{code:string,box:string,label:string,designation:?string,user:?User,name:?string,position:?string}> */
    public function snapshotFor(Carbon $on): array
    {
        return PayrollSignatorySlot::where('is_active', true)->orderBy('sign_order')->orderBy('id')->get()
            ->map(function (PayrollSignatorySlot $s) use ($on) {
                $u = $this->holder($s, $on);

                return [
                    'code' => $s->code, 'box' => $s->box, 'label' => $s->label, 'designation' => $s->designation,
                    'user' => $u, 'name' => $u?->name, 'position' => $u?->position,
                ];
            })->all();
    }

    public function update(PayrollSignatorySlot $slot, array $data, ?int $by): PayrollSignatorySlot
    {
        $data = array_intersect_key($data, array_flip(['label', 'designation', 'resolver', 'resolver_value', 'acting_user_id', 'acting_from', 'acting_to', 'is_active']));
        if (isset($data['resolver']) && ! in_array($data['resolver'], PayrollSignatorySlot::RESOLVERS, true)) {
            throw new InvalidArgumentException('The resolver must be position, role or user.');
        }

        $old = $slot->only(array_keys($data));
        $slot->update($data);
        AuditLogger::log([
            'action' => 'payroll_signatory_updated', 'auditable_type' => PayrollSignatorySlot::class, 'auditable_id' => $slot->id,
            'new_values' => ['slot' => $slot->code, 'from' => $old, 'to' => $data, 'by' => $by],
        ]);

        return $slot->fresh();
    }
}
