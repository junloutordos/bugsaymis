<?php

namespace App\Services\Payroll\Workbench;

use App\Models\Payroll\PayrollPeriod;
use App\Models\Payroll\PayrollPeriodEvent;
use App\Models\Payroll\PayrollPeriodSignature;
use App\Models\Payroll\PayrollSignatorySlot;
use App\Models\SignatorySnapshot;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DigitalSignatureService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Status machine and PIN signing for a payroll:
 * computed → in_certification → approved (Director signed) → paid (Cashier signed) → closed (release).
 * Holders are snapshotted at submission; reopening is restricted and voids every signature.
 */
class PayrollCertificationService
{
    public function __construct(
        private PayrollSignatoryService $signatories,
        private DigitalSignatureService $signatures,
        private PayrollGateService $gate,
    ) {
    }

    public function submit(PayrollPeriod $p, ?int $by): PayrollPeriod
    {
        if ($p->status !== 'computed') {
            throw new PayrollCertificationException('Only a computed payroll can be submitted for certification.');
        }
        $lines = $p->lines()->get();
        if ($lines->isEmpty()) {
            throw new PayrollCertificationException('There are no employees on this payroll.');
        }
        $errors = $lines->filter(fn ($l) => collect($l->flags_json ?? [])->contains(fn ($f) => ($f['severity'] ?? null) === 'error'));
        if ($errors->isNotEmpty()) {
            throw new PayrollCertificationException($errors->count().' employee row(s) have a problem to fix first (no salary or a negative net pay): '.$errors->take(3)->pluck('name')->implode('; ').'.');
        }

        $snapshot = $this->signatories->snapshotFor(now());
        $missing = collect($snapshot)->filter(fn ($s) => $s['user'] === null)->pluck('code');
        if ($missing->isNotEmpty()) {
            throw new PayrollCertificationException('No signatory found for slot(s) '.$missing->implode(', ').'. Set them on the Signatories page first.');
        }

        return DB::transaction(function () use ($p, $by, $snapshot) {
            $p = PayrollPeriod::lockForUpdate()->findOrFail($p->id);   // a double-click / second request must not create a second set of signature rows
            if ($p->status !== 'computed') {
                throw new PayrollCertificationException('This payroll was already submitted for certification.');
            }
            foreach ($snapshot as $s) {
                PayrollPeriodSignature::create([
                    'period_id' => $p->id, 'slot_code' => $s['code'], 'user_id' => $s['user']->id,
                    'name_snapshot' => $s['name'], 'position_snapshot' => $s['position'], 'designation_snapshot' => $s['designation'],
                ]);
                SignatorySnapshot::create([
                    'signable_type' => PayrollPeriod::class, 'signable_id' => $p->id, 'role_label' => mb_substr('Payroll '.$s['code'].' — '.$s['label'], 0, 100),
                    'user_id' => $s['user']->id, 'name_snapshot' => $s['name'], 'position_snapshot' => $s['position'], 'captured_at' => now(),
                ]);
            }
            $p->update(['status' => 'in_certification', 'submitted_at' => now()]);
            $this->event($p, 'submitted', $by);
            $this->audit('payroll_submitted', $p, ['signatories' => collect($snapshot)->pluck('name', 'code')->all()]);

            return $p->fresh();
        });
    }

    /** @return array<int,string> slot codes that may sign right now */
    public function nextSlots(PayrollPeriod $p): array
    {
        if (! in_array($p->status, ['in_certification', 'approved'], true)) {
            return [];
        }
        $orders = PayrollSignatorySlot::pluck('sign_order', 'code');
        $rows = $p->signatures()->whereNull('voided_at')->get();
        $next = [];
        foreach ($rows->whereNull('signed_at') as $r) {
            $mine = (int) ($orders[$r->slot_code] ?? 99);
            $blocked = $rows->contains(fn ($o) => $o->signed_at === null && (int) ($orders[$o->slot_code] ?? 99) < $mine);
            if (! $blocked) {
                $next[] = $r->slot_code;
            }
        }
        $min = $next ? min(array_map(fn ($c) => (int) $orders[$c], $next)) : null;

        return array_values(array_filter($next, fn ($c) => (int) $orders[$c] === $min));
    }

    public function sign(PayrollPeriod $p, string $slotCode, User $signer, ?string $pin): PayrollPeriodSignature
    {
        if (! in_array($slotCode, $this->nextSlots($p), true)) {
            throw new PayrollCertificationException('That signature is not due yet — signatures go in order: A, then B, then C, then D.');
        }
        $row = $p->signatures()->whereNull('voided_at')->where('slot_code', $slotCode)->firstOrFail();
        if (! $this->mayStandIn($row, $signer)) {
            throw new PayrollCertificationException("Only {$row->name_snapshot} ({$row->designation_snapshot}) can sign this slot.");
        }
        if ($slotCode === 'C') {
            $issue = collect($this->gate->check($p->year, $p->month)['issues'])->firstWhere('code', 'lates_unposted');
            if ($issue) {
                throw new PayrollCertificationException('The Director cannot approve yet: '.$issue['message'].' Ask HR to post Lates & Undertime first.');
            }
        }

        $this->signatures->assertSigningPin($signer, $pin, true);   // throws a ValidationException on a bad / missing PIN

        return DB::transaction(function () use ($p, $row, $slotCode, $signer) {
            $p = PayrollPeriod::lockForUpdate()->findOrFail($p->id);
            $row = $row->fresh();
            if ($row->signed_at !== null || $row->voided_at !== null || ! in_array($slotCode, $this->nextSlots($p), true)) {
                throw new PayrollCertificationException('That box was already signed or is no longer due.');
            }
            $sig = $this->signatures->sign(
                $signer, PayrollPeriod::class, $p->id, "Payroll {$p->payroll_no} — slot {$slotCode}",
                $this->contentHash($p),
                ['stage' => 'payroll_'.strtolower($slotCode), 'slot' => $slotCode],
            );
            $row->update([
                'user_id' => $signer->id, 'name_snapshot' => $signer->name, 'position_snapshot' => $signer->position,
                'digital_signature_id' => $sig->id, 'signed_at' => now(),
            ]);

            if ($slotCode === 'C') {
                $p->update(['status' => 'approved', 'approved_at' => now()]);
            } elseif ($slotCode === 'D') {
                $p->update(['status' => 'paid', 'paid_at' => now()]);
            }
            $this->event($p, 'signed', $signer->id, null, ['slot' => $slotCode]);
            $this->audit('payroll_signed', $p, ['slot' => $slotCode, 'signer' => $signer->name]);

            return $row->fresh();
        });
    }

    public function reopen(PayrollPeriod $p, User $by, string $reason): PayrollPeriod
    {
        if (strlen(trim($reason)) < 5) {
            throw new PayrollCertificationException('Give a reason of at least 5 characters.');
        }
        if (! in_array($p->status, ['in_certification', 'approved', 'paid'], true)) {
            throw new PayrollCertificationException($p->status === 'closed' ? 'A released payroll cannot be reopened.' : 'This payroll is not in certification.');
        }
        if (! $this->mayReopen($p, $by)) {
            throw new PayrollCertificationException('Only the Administrator or the Accountant who certifies this payroll can reopen it.');
        }

        return DB::transaction(function () use ($p, $by, $reason) {
            $p->signatures()->whereNull('voided_at')->update(['voided_at' => now(), 'void_reason' => trim($reason)]);
            $p->update(['status' => 'computed', 'submitted_at' => null, 'approved_at' => null, 'paid_at' => null]);
            $this->event($p, 'reopened', $by->id, trim($reason));
            $this->audit('payroll_reopened', $p, ['reason' => trim($reason), 'by' => $by->name]);

            return $p->fresh();
        });
    }

    /** Stable content to sign: payroll number, totals and every row's net pay. */
    public function contentHash(PayrollPeriod $p): string
    {
        $lines = $p->lines()->orderBy('id')->get(['id', 'net', 'gross', 'total_deductions']);

        return hash('sha256', implode('|', [
            $p->payroll_no, $p->year.'-'.$p->month, $lines->count(),
            number_format((float) $lines->sum('gross'), 2, '.', ''), number_format((float) $lines->sum('total_deductions'), 2, '.', ''), number_format((float) $lines->sum('net'), 2, '.', ''),
            $lines->map(fn ($l) => $l->id.':'.number_format((float) $l->net, 2, '.', ''))->implode(','),
        ]));
    }

    /** Everything the certification panel needs for one viewer. */
    public function panel(PayrollPeriod $p, User $viewer): array
    {
        $rows = $p->signatures()->whereNull('voided_at')->get()->keyBy('slot_code');
        $live = collect($this->signatories->snapshotFor(now()))->keyBy('code');
        $next = $this->nextSlots($p);

        $slots = PayrollSignatorySlot::where('is_active', true)->orderBy('sign_order')->orderBy('id')->get()->map(function ($slot) use ($rows, $live, $next, $viewer) {
            $row = $rows->get($slot->code);

            return [
                'code' => $slot->code, 'box' => $slot->box, 'label' => $slot->label,
                'designation' => $row?->designation_snapshot ?? $slot->designation,
                'name' => $row?->name_snapshot ?? ($live[$slot->code]['name'] ?? null), 'position' => $row?->position_snapshot ?? ($live[$slot->code]['position'] ?? null),
                'signed' => (bool) $row?->isValid(), 'signed_at' => $row?->signed_at?->toIso8601String(),
                'is_next' => in_array($slot->code, $next, true), 'mine' => $row ? $this->mayStandIn($row, $viewer) : false,
            ];
        })->values()->all();

        return [
            'status' => $p->status, 'slots' => $slots, 'nextSlots' => $next,
            'canSign' => collect($slots)->contains(fn ($s) => $s['is_next'] && $s['mine']),
            'mySlots' => collect($slots)->filter(fn ($s) => $s['is_next'] && $s['mine'])->pluck('code')->values()->all(),
            'hasPin' => ! empty($viewer->signature_pin),
            'canReopen' => in_array($p->status, ['in_certification', 'approved', 'paid'], true) && $this->mayReopen($p, $viewer),
            'events' => $p->events()->with('by:id,name')->latest('id')->limit(15)->get()->map(fn ($e) => [
                'event' => $e->event, 'by' => $e->by?->name, 'reason' => $e->reason, 'meta' => $e->meta, 'at' => $e->created_at?->toIso8601String(),
            ])->all(),
            'scan' => ['present' => (bool) $p->wet_scan_path, 'uploaded_at' => $p->wet_scan_uploaded_at?->toIso8601String()],
        ];
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function mayStandIn(PayrollPeriodSignature $row, User $signer): bool
    {
        if ($row->user_id === $signer->id) {
            return true;
        }
        $slot = PayrollSignatorySlot::where('code', $row->slot_code)->first();
        $today = Carbon::today()->toDateString();

        return $slot && $slot->acting_user_id === $signer->id
            && (! $slot->acting_from || $slot->acting_from->toDateString() <= $today)
            && (! $slot->acting_to || $slot->acting_to->toDateString() >= $today);
    }

    private function mayReopen(PayrollPeriod $p, User $by): bool
    {
        if ($by->isSuperAdmin()) {
            return true;
        }
        $accountant = $p->signatures()->where('slot_code', 'B')->orderByDesc('id')->first();

        return $accountant && $accountant->user_id === $by->id;
    }

    private function event(PayrollPeriod $p, string $event, ?int $by, ?string $reason = null, ?array $meta = null): void
    {
        PayrollPeriodEvent::create(['period_id' => $p->id, 'event' => $event, 'by_user_id' => $by, 'reason' => $reason, 'meta' => $meta]);
    }

    private function audit(string $action, PayrollPeriod $p, array $values): void
    {
        AuditLogger::log(['action' => $action, 'auditable_type' => PayrollPeriod::class, 'auditable_id' => $p->id, 'new_values' => $values]);
    }
}
