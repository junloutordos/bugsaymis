<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\Item;
use App\Models\RequestCenter\RecordRequest;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/** Shapes a request for the screens. Requesters never receive files, staff names or internal remarks. */
class RequestPresenter
{
    public const LABELS = [
        'submitted' => 'Submitted', 'received' => 'Received', 'processing' => 'Under Processing', 'ready' => 'Ready for Release',
        'released' => 'Released', 'returned' => 'Returned', 'disapproved' => 'Disapproved', 'cancelled' => 'Cancelled',
    ];

    public function __construct(private WorkingDays $days, private RequestService $service) {}

    public function summary(RecordRequest $r): array
    {
        $r->loadMissing('items.steps');
        $active = $r->items->whereNull('disapproved_at');

        return [
            'id' => $r->id,
            'number' => $r->number,
            'series' => $r->series,
            'status' => $r->status,
            'status_label' => self::LABELS[$r->status],
            'scholar_name' => $r->scholar_name,
            'requester_name' => $r->requester_name,
            'documents' => $r->items->pluck('name')->all(),
            'total_fee' => $active->sum(fn (Item $i) => $i->total()),
            'due_date' => $active->max('due_date')?->format('Y-m-d'),
            'submitted_at' => $r->submitted_at->toIso8601String(),
            'released_at' => $r->released_at?->toIso8601String(),
        ];
    }

    public function forRequester(RecordRequest $r): array
    {
        $r->loadMissing('items.steps');

        return $this->summary($r) + [
            'purpose' => $r->purpose,
            'requirements' => $r->status === 'returned' ? $this->service->requirements($r) : [],
            'reason' => in_array($r->status, ['returned', 'disapproved', 'cancelled'], true) ? $r->status_reason : null,
            'or_number' => $r->or_number,
            'order_number' => $r->paymentOrder?->number,
            'items' => $r->items->map(fn (Item $i) => [
                'name' => $i->name, 'total' => $i->total(), 'arta_class' => $i->arta_class,
                'processing_days' => $i->processing_days, 'due_date' => $i->due_date?->format('Y-m-d'),
                'disapproved' => (bool) $i->disapproved_at,
            ])->all(),
            'can_survey' => $r->status === 'released' && ! app(SurveyRecorder::class)->answered($r),
            'can_cancel' => in_array($r->status, ['submitted', 'returned'], true),
            'timeline' => $this->timeline($r),
        ];
    }

    public function forStaff(RecordRequest $r, User $user): array
    {
        // Shown to the person claiming the document, to rate on their own phone.
        $rate = $r->status === 'released' && ! app(SurveyRecorder::class)->answered($r)
            ? url(URL::temporarySignedRoute('request-center.public.rate', now()->addDay(), $r, false)) : null;

        $r->load('items.steps', 'attachments', 'events');

        // The claimant's queue number, so their visit and this document are rated once.
        $desk = app(QueueDesk::class);
        $tickets = $r->status === 'ready' ? $desk->claimantTickets($r) : collect();
        $mine = $tickets->filter(fn ($t) => $t->status === 'serving' && $t->window && $desk->operates($t->window, $user));
        $suggested = $tickets->firstWhere('request_id', $r->id) ?? ($mine->count() === 1 ? $mine->first() : null);

        return $this->summary($r) + [
            'release_tickets' => $tickets->map(fn ($t) => [
                'id' => $t->id, 'code' => $t->code, 'window' => $t->window?->name, 'serving' => $t->status === 'serving',
            ])->values()->all(),
            'release_ticket_id' => $suggested?->id,
            'survey_qr' => $rate ? Qr::dataUri($rate) : null,
            'purpose' => $r->purpose,
            'requester_kind' => $r->requester_kind,
            'batch_year' => $r->batch_year,
            'email' => $r->email,
            'contact' => $r->contact,
            'or_number' => $r->or_number,
            'amount_paid' => $r->amount_paid,
            'order_number' => $r->paymentOrder?->number,
            'claimed_by_name' => $r->claimed_by_name,
            'id_presented' => $r->id_presented,
            'reason' => $r->status_reason,
            'arta' => $this->arta($r),
            'requirements' => $r->status === 'returned' ? $this->service->requirements($r) : [],
            'holds' => $this->service->holds($r->items->whereNull('disapproved_at'), $user),
            'attachments' => $r->attachments->map(fn ($a) => [
                'id' => $a->id, 'key' => $a->requirement_key, 'name' => $a->original_filename, 'verified' => (bool) $a->verified_at,
            ])->all(),
            'items' => $r->items->map(function (Item $i) use ($user) {
                $current = $i->currentStep();

                return [
                    'id' => $i->id, 'name' => $i->name, 'total' => $i->total(), 'due_date' => $i->due_date?->format('Y-m-d'),
                    'disapproved' => (bool) $i->disapproved_at,
                    'steps' => $i->steps->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'kind' => $s->kind, 'status' => $s->status, 'role' => $s->role_name])->all(),
                    'can_complete' => $current && $current->kind !== 'release' && $this->service->canAct($current, $user),
                    'can_release' => $current && $current->kind === 'release' && $this->service->canAct($current, $user),
                ];
            })->all(),
            'events' => $r->events->map(fn ($e) => [
                'action' => str_replace('_', ' ', $e->action), 'remarks' => $e->remarks, 'at' => $e->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /** ARTA time at a glance: [label, tone]. */
    public function arta(RecordRequest $r): array
    {
        $r->loadMissing('items.steps');
        $active = $r->items->whereNull('disapproved_at');

        if (in_array($r->status, ['disapproved', 'cancelled'], true)) {
            return ['label' => '—', 'tone' => 'slate'];
        }
        if (! $r->received_at) {
            return ['label' => 'Not started', 'tone' => 'slate'];
        }
        if (in_array($r->status, ['ready', 'released'], true)) {
            $late = $active->contains(fn (Item $i) => $i->ready_at && $i->due_date
                && $i->ready_at->copy()->timezone('Asia/Manila')->toDateString() > $i->due_date->toDateString());

            return $late ? ['label' => 'Missed', 'tone' => 'red'] : ['label' => 'Met', 'tone' => 'green'];
        }
        if ($active->contains(fn (Item $i) => $i->paused_at !== null)) {
            return ['label' => 'Clock paused', 'tone' => 'amber'];
        }
        $due = $active->reject(fn (Item $i) => $i->currentStep()?->kind === 'release')->min('due_date');
        $today = now('Asia/Manila')->startOfDay();
        if (! $due) {
            return ['label' => '—', 'tone' => 'slate'];
        }
        if ($due->toDateString() === $today->toDateString()) {
            return ['label' => 'Due today', 'tone' => 'amber'];
        }
        if ($due->toDateString() < $today->toDateString()) {
            $n = max(1, $this->days->between($due, $today));

            return ['label' => $n.' '.($n === 1 ? 'day' : 'days').' late', 'tone' => 'red'];
        }
        $n = $this->days->between($today, $due);

        return ['label' => $n.' '.($n === 1 ? 'day' : 'days').' left', 'tone' => 'slate'];
    }

    private function timeline(RecordRequest $r): array
    {
        $paid = $r->items->flatMap->steps->where('kind', 'payment')->where('status', '!=', 'skipped');
        $order = ['submitted' => 0, 'received' => 1, 'processing' => 3, 'ready' => 4, 'released' => 5];
        $reached = $order[$r->status] ?? ($r->received_at ? 1 : 0); // returned falls back to where it was
        $stamp = fn ($at) => $at?->toIso8601String();

        $steps = [
            ['label' => 'Submitted', 'at' => $stamp($r->submitted_at), 'order' => 0],
            ['label' => 'Received', 'at' => $stamp($r->received_at), 'order' => 1],
        ];
        if ($paid->isNotEmpty()) {
            $done = $paid->every(fn ($s) => $s->status === 'done');
            $steps[] = ['label' => 'Payment', 'at' => $done ? $stamp($paid->max('completed_at')) : null, 'order' => 2, 'done' => $done];
        }
        $steps[] = ['label' => 'Under Processing', 'at' => null, 'order' => 3];
        $steps[] = ['label' => 'Ready for Release', 'at' => $stamp($r->ready_at), 'order' => 4];
        $steps[] = ['label' => 'Released', 'at' => $stamp($r->released_at), 'order' => 5];

        // Work cannot be "processing" past a payment that has not been made.
        $unpaid = $paid->isNotEmpty() && ! $paid->every(fn ($s) => $s->status === 'done');
        if ($unpaid && $reached === 3) {
            $reached = 2;
        }

        return array_map(fn ($s) => [
            'label' => $s['label'],
            'at' => $s['at'],
            'state' => ($s['done'] ?? false) || ($s['order'] < $reached && ($s['done'] ?? null) !== false) || ($r->status === 'released')
                ? 'done'
                : ($s['order'] === $reached ? 'now' : 'next'),
        ], $steps);
    }
}
