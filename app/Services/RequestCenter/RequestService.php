<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\Attachment;
use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\Item;
use App\Models\RequestCenter\ItemStep;
use App\Models\RequestCenter\PaymentOrder;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The only place a request changes state. */
class RequestService
{
    private const PAYMENT_KINDS = ['order_of_payment', 'payment'];

    private const OPEN = ['submitted', 'received', 'processing', 'returned', 'ready'];

    public function __construct(
        private RequestNumber $numbers,
        private WorkingDays $days,
        private AttachmentStore $files,
        private Notifier $notifier,
    ) {}

    /**
     * @return array{0:RecordRequest,1:string} the request and its tracking token (only the hash is kept)
     */
    public function file(array $data, array $typeIds, array $attachments, ?User $user): array
    {
        // Neither claim is taken on the caller's word: internal requests need a signed-in employee,
        // and only counter staff may skip the online requirements.
        $walkIn = (bool) ($data['walk_in'] ?? false);
        abort_if($data['series'] === 'I' && ! $user, 403);
        abort_if($walkIn && ! $user?->hasPermission('request-center.process'), 403);
        $types = DocumentType::with('steps')->where('is_active', true)->whereIn('id', array_unique($typeIds))->get();
        if ($types->isEmpty() || $types->count() !== count(array_unique($typeIds))) {
            throw ValidationException::withMessages(['documents' => 'Choose documents that are currently offered.']);
        }
        $audience = ['A' => 'alumni', 'S' => 'student', 'I' => 'personnel'][$data['series']];
        if ($types->contains(fn ($t) => ! in_array($audience, $t->audiences, true))) {
            throw ValidationException::withMessages(['documents' => 'One of these documents is not offered to you.']);
        }

        $files = $this->only($this->files->decode($attachments), $types);
        if (! $walkIn && $data['series'] !== 'I') {
            $required = $types->flatMap(fn ($t) => collect($t->requirements)->where('required', true)->pluck('label', 'key'))->all();
            if (in_array($data['requester_kind'] ?? 'self', ['representative', 'parent_guardian'], true)) {
                $required += ['requester_id' => 'Your own valid ID', 'authorization_letter' => 'Authorization letter'];
            }
            $missing = array_diff_key($required, array_flip(array_column($files, 'key')));
            if ($missing) {
                throw ValidationException::withMessages(['attachments' => 'Attach: '.implode(', ', $missing).'.']);
            }
        }

        $request = DB::transaction(function () use ($data, $types, $files, $user, $walkIn) {
            $request = RecordRequest::create([
                'number' => Str::random(24), // the real number is taken after the uploads
                'series' => $data['series'],
                'requester_kind' => $data['requester_kind'] ?? 'self',
                'requester_name' => $data['requester_name'],
                'scholar_name' => $data['scholar_name'],
                'batch_year' => $data['batch_year'] ?? null,
                'pisaysystem_id' => $data['pisaysystem_id'] ?? null,
                'user_id' => $data['series'] === 'I' && ! $walkIn ? $user?->id : null,
                'email' => $data['email'] ?? null,
                'contact' => $data['contact'] ?? null,
                'purpose' => $data['purpose'],
                'status' => 'submitted',
                'token_hash' => hash('sha256', Str::random(48)), // replaced below, once the id exists
                'token_nonce' => Str::random(40),
                'submitted_at' => now(),
                'privacy_consent_at' => empty($data['consent']) ? null : now(),
            ]);

            foreach ($types as $type) {
                $item = $request->items()->create([
                    'document_type_id' => $type->id, 'name' => $type->name, 'fee' => $type->fee, 'fee_unit' => $type->fee_unit,
                    'pages' => max(1, (int) ($data['pages'][$type->id] ?? 1)), 'arta_class' => $type->arta_class,
                    'processing_days' => $type->processing_days, 'release_mode' => $type->release_mode,
                ]);
                foreach ($type->steps as $step) {
                    $free = (float) $type->fee === 0.0 && in_array($step->kind, self::PAYMENT_KINDS, true);
                    $item->steps()->create($step->only(['position', 'name', 'kind', 'role_name', 'user_id']) + ['status' => $free ? 'skipped' : 'pending']);
                }
            }

            $request->update(['token_hash' => hash('sha256', $this->trackingToken($request))]);
            $this->files->store($request, $files);
            $request->update(['number' => $this->numbers->next($data['series'])]);
            $this->event($request, $user, $walkIn ? 'walk_in' : 'submitted', null, 'submitted');

            return $request;
        });

        $token = $this->trackingToken($request);
        $this->notifier->requester($request, 'submitted');
        $this->notifier->staff($request);

        return [$request->load('items.steps', 'attachments'), $token];
    }

    /**
     * The private link of a request. Signed from the server key, so it is unguessable and can be
     * emailed again without cancelling the copy the requester already has.
     */
    public function trackingToken(RecordRequest $request): string
    {
        return substr(hash_hmac('sha256', "rc-track|{$request->id}|{$request->token_nonce}", config('app.key')), 0, 48);
    }

    /** Withdraws the current private link (say, one that was forwarded) and emails the new one. */
    public function replaceLink(RecordRequest $request, User $user): void
    {
        abort_unless($user->hasPermission('request-center.manage') || $this->holds($this->activeItems($request), $user), 403);
        abort_if(blank($request->email), 409, 'This request has no email address to send a link to.');

        $request->update(['token_nonce' => Str::random(40)]);
        $token = $this->trackingToken($request);
        $request->update(['token_hash' => hash('sha256', $token)]);
        $this->event($request, $user, 'link_replaced');
        $this->notifier->links($request->email, [['number' => $request->number, 'url' => route('request-center.public.track', $token)]]);
    }

    public function canAct(ItemStep $step, User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return ($step->user_id && $step->user_id === $user->id) || ($step->role_name && $user->hasRole($step->role_name));
    }

    public function verify(Attachment $attachment, User $user): void
    {
        $this->locked($attachment->request, function (RecordRequest $r) use ($attachment, $user) {
            $this->mustBe($r, ['submitted', 'received', 'processing', 'ready']);
            abort_unless($this->holds($this->activeItems($r), $user), 403);
            if (! $attachment->verified_at) {
                $attachment->update(['verified_by' => $user->id, 'verified_at' => now()]);
                $this->event($r, $user, 'requirement_verified', remarks: $attachment->original_filename);
            }
        });
    }

    /** True when the user can act on where one of the documents is now (or will start). */
    public function holds($items, User $user): bool
    {
        return $items->contains(function (Item $i) use ($user) {
            $step = $i->currentStep() ?? $i->steps->firstWhere('status', 'pending');

            return $step && $this->canAct($step, $user);
        });
    }

    /** What this request may be asked for: its documents' requirements, plus a representative's own papers. */
    public function requirements(RecordRequest $request): array
    {
        $all = DocumentType::whereIn('id', $request->items()->pluck('document_type_id'))->get()
            ->flatMap(fn (DocumentType $t) => $t->requirements);
        if (in_array($request->requester_kind, ['representative', 'parent_guardian'], true)) {
            $all = $all->concat([['key' => 'requester_id', 'label' => 'Your own valid ID'], ['key' => 'authorization_letter', 'label' => 'Authorization letter']]);
        }

        return $all->unique('key')->map(fn ($r) => ['key' => $r['key'], 'label' => $r['label']])->values()->all();
    }

    private function only(array $files, $types): array
    {
        $allowed = $types->flatMap(fn ($t) => array_column($t->requirements, 'key'))->push('requester_id', 'authorization_letter')->all();

        return array_values(array_filter($files, fn ($f) => in_array($f['key'], $allowed, true)));
    }

    private function mustHaveVerifiedFiles(RecordRequest $request): void
    {
        abort_if($request->attachments()->whereNull('verified_at')->exists(), 409, 'Verify the new attachments first.');
    }

    public function receive(RecordRequest $request, User $user): void
    {
        $this->locked($request, function (RecordRequest $r) use ($user) {
            $this->mustBe($r, ['submitted']);
            $items = $this->activeItems($r);
            abort_unless($items->contains(fn (Item $i) => ($first = $i->steps->firstWhere('status', 'pending')) && $this->canAct($first, $user)), 403);
            if ($r->attachments()->whereNull('verified_at')->exists()) {
                throw ValidationException::withMessages(['attachments' => 'Verify every attached requirement before receiving the request.']);
            }

            $r->update(['received_at' => now()]);
            foreach ($items as $item) {
                $item->update(['due_date' => $this->days->add(now('Asia/Manila'), $item->processing_days)->toDateString()]);
                $this->startNext($item);
            }
            $this->settle($r, $user, 'received');
        });
    }

    public function completeStep(ItemStep $step, User $user, array $input = []): void
    {
        $this->locked($step->item->request, function (RecordRequest $r) use ($step, $user, $input) {
            $this->mustBe($r, ['received', 'processing']);
            $this->mustHaveVerifiedFiles($r);
            $items = $this->activeItems($r);
            $current = $items->firstWhere('id', $step->item_id)?->currentStep();
            abort_unless($current && $current->id === $step->id && $current->kind !== 'release', 409, 'This step is not waiting to be done.');
            abort_unless($this->canAct($current, $user), 403);

            $targets = collect([$current]);
            if (in_array($current->kind, self::PAYMENT_KINDS, true)) {
                // Payment is asked once per request, so every paid document must have reached it.
                $waiting = $items->filter(fn (Item $i) => $i->id !== $current->item_id && $i->steps->where('kind', $current->kind)->where('status', 'pending')->isNotEmpty());
                abort_if($waiting->isNotEmpty(), 409, 'Review the other documents on this request first.');
                $targets = $items->map(fn (Item $i) => $i->currentStep())->filter(fn (?ItemStep $s) => $s?->kind === $current->kind)->values();
            }
            if ($current->kind === 'payment') {
                if (blank($input['or_number'] ?? null) || ! is_numeric($input['amount_paid'] ?? null)) {
                    throw ValidationException::withMessages(['or_number' => 'Enter the official receipt number and the amount paid.']);
                }
                $r->update(['or_number' => $input['or_number'], 'amount_paid' => $input['amount_paid'], 'or_date' => $input['or_date'] ?? now('Asia/Manila')->toDateString()]);
            }

            if ($current->kind === 'order_of_payment') {
                $this->issueOrder($r, $items->whereIn('id', $targets->pluck('item_id')), $user);
            }

            foreach ($targets as $target) {
                $target->update(['status' => 'done', 'completed_by' => $user->id, 'completed_at' => now(), 'remarks' => $input['remarks'] ?? null]);
                $this->startNext($items->firstWhere('id', $target->item_id)->load('steps'));
            }
            $this->settle($r, $user, 'step_done', $current->name);
        });
    }

    public function returnToRequester(RecordRequest $request, User $user, string $reason): void
    {
        $this->locked($request, function (RecordRequest $r) use ($user, $reason) {
            $this->mustBe($r, ['submitted', 'received', 'processing']);
            $items = $this->activeItems($r);
            abort_unless($items->contains(fn (Item $i) => $this->canAct($i->currentStep() ?? $i->steps->firstWhere('status', 'pending'), $user)), 403);
            foreach ($items as $item) {
                if ($r->received_at && ! $item->paused_at) {
                    $item->update(['paused_at' => now()]);
                }
            }
            $from = $r->status;
            $r->update(['status' => 'returned', 'status_reason' => $reason]);
            $this->event($r, $user, 'returned', $from, 'returned', $reason);
        });
        $this->notifier->requester($request->refresh(), 'returned');
    }

    public function resubmit(RecordRequest $request, array $attachments): void
    {
        $files = $this->files->decode($attachments);
        $this->locked($request, function (RecordRequest $r) use ($files) {
            $this->mustBe($r, ['returned']);
            if (array_diff(array_column($files, 'key'), array_column($this->requirements($r), 'key'))) {
                throw ValidationException::withMessages(['attachments' => 'One of these files is not a requirement of this request.']);
            }
            $this->files->store($r, $files);
            $r->update(['status' => $r->received_at ? 'received' : 'submitted', 'status_reason' => null]);
            foreach ($this->activeItems($r) as $item) {
                $item->steps->whereIn('status', ['current', 'pending'])->each->update(['notified_at' => null]);
                if ($item->currentStep()?->kind !== 'payment') {
                    $this->resume($item);
                }
            }
            $this->settle($r, null, 'resubmitted');
        });
        $this->notifier->staff($request->refresh());
    }

    public function disapprove(Item $item, User $user, string $reason): void
    {
        $this->locked($item->request, function (RecordRequest $r) use ($item, $user, $reason) {
            $this->mustBe($r, ['submitted', 'received', 'processing', 'returned']);
            $target = $this->activeItems($r)->firstWhere('id', $item->id);
            abort_unless($target, 409, 'This document is already disapproved.');
            abort_unless($this->canAct($target->currentStep() ?? $target->steps->firstWhere('status', 'pending'), $user), 403);
            $target->update(['disapproved_at' => now(), 'paused_at' => null]);
            $target->steps()->whereIn('status', ['pending', 'current'])->update(['status' => 'skipped']);
            $r->update(['status_reason' => $reason]);
            $this->event($r, $user, 'disapproved', remarks: "{$target->name}: {$reason}", itemId: $target->id);
            $this->settle($r, $user, 'disapproved_item');
        });
        $this->notifier->requester($item->request->refresh(), 'disapproved');
    }

    public function cancel(RecordRequest $request, string $reason): void
    {
        $this->locked($request, function (RecordRequest $r) use ($reason) {
            $this->mustBe($r, ['submitted', 'returned']);
            $from = $r->status;
            $r->update(['status' => 'cancelled', 'status_reason' => $reason]);
            $this->event($r, null, 'cancelled', $from, 'cancelled', $reason);
        });
    }

    public function release(RecordRequest $request, User $user, string $claimedBy, string $idPresented, ?Ticket $ticket = null): void
    {
        $this->locked($request, function (RecordRequest $r) use ($user, $claimedBy, $idPresented, $ticket) {
            $this->mustBe($r, ['ready']);
            $this->mustHaveVerifiedFiles($r);
            $steps = $this->activeItems($r)->map(fn (Item $i) => $i->currentStep())->filter();
            abort_unless($steps->contains(fn (ItemStep $s) => $this->canAct($s, $user)), 403);
            foreach ($steps as $step) {
                $step->update(['status' => 'done', 'completed_by' => $user->id, 'completed_at' => now()]);
            }
            $r->update(['status' => 'released', 'released_at' => now(), 'released_by' => $user->id, 'claimed_by_name' => $claimedBy, 'id_presented' => $idPresented]);
            if ($ticket) { // before the email, which asks for a rating only if there is none
                $held = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
                abort_if($held->request_id !== null && $held->request_id !== $r->id, 409, 'That queue number was just linked to another request.');
                $held->update(['request_id' => $r->id]);
            }
            $this->event($r, $user, 'released', 'ready', 'released', "Claimed by {$claimedBy}");
        });
        $this->notifier->requester($request->refresh(), 'released');
    }

    /** The amounts are copied, so a later fee change never alters an order already issued. */
    private function issueOrder(RecordRequest $request, $items, User $user): void
    {
        $lines = $items->map(fn (Item $i) => ['name' => $i->name, 'pages' => $i->fee_unit === 'per_page' ? $i->pages : 1, 'total' => $i->total()])->values()->all();
        PaymentOrder::updateOrCreate(['request_id' => $request->id], [
            'number' => PaymentOrder::where('request_id', $request->id)->value('number') ?? $this->numbers->next('O'),
            'amount' => array_sum(array_column($lines, 'total')), 'lines' => $lines, 'issued_by' => $user->id,
        ]);
    }

    private function locked(RecordRequest $request, callable $work): void
    {
        DB::transaction(fn () => $work(RecordRequest::whereKey($request->id)->lockForUpdate()->firstOrFail()));
        $request->refresh();
    }

    private function mustBe(RecordRequest $request, array $statuses): void
    {
        abort_unless(in_array($request->status, $statuses, true), 409, 'The request is '.$request->status.'. This cannot be done now.');
    }

    private function activeItems(RecordRequest $request)
    {
        return $request->items()->with('steps')->whereNull('disapproved_at')->orderBy('id')->get();
    }

    private function startNext(Item $item): void
    {
        $next = $item->steps->firstWhere('status', 'pending');
        if (! $next) {
            return;
        }
        $next->update(['status' => 'current']);
        if ($next->kind === 'release') {
            $item->update(['ready_at' => now()]); // each document is judged on its own due date
        }
        // Only waiting for the client to pay stops the clock; preparing the order is office work.
        if ($next->kind === 'payment') {
            $item->paused_at ?: $item->update(['paused_at' => now()]);
        } else {
            $this->resume($item);
        }
    }

    /** Gives back the working days spent paused (returned to the requester, or waiting for payment). */
    private function resume(Item $item): void
    {
        if ($item->paused_at && $item->due_date) {
            $lost = $this->days->between($item->paused_at->copy()->timezone('Asia/Manila'), now('Asia/Manila'));
            $item->update(['due_date' => $this->days->add($item->due_date, $lost)->toDateString(), 'paused_at' => null, 'paused_days' => $item->paused_days + $lost]);
        }
    }

    /** Works out the request status from its documents and records what happened. */
    private function settle(RecordRequest $request, ?User $user, string $action, ?string $remarks = null): void
    {
        $from = $request->getOriginal('status');
        $items = $this->activeItems($request);

        $status = match (true) {
            $items->isEmpty() => 'disapproved',
            $request->status === 'returned' => 'returned',
            ! $request->received_at => 'submitted',
            $items->every(fn (Item $i) => $i->currentStep()?->kind === 'release') => 'ready',
            $items->contains(fn (Item $i) => $i->steps->contains('status', 'done')) => 'processing',
            default => 'received',
        };

        $becameReady = $status === 'ready' && $from !== 'ready';
        $request->update(['status' => $status] + ($becameReady ? ['ready_at' => now()] : []));
        $this->event($request, $user, $action, $from, $status, $remarks);

        if ($becameReady) {
            DB::afterCommit(fn () => $this->notifier->requester($request, 'ready'));
        }
        if (in_array($status, self::OPEN, true)) {
            DB::afterCommit(fn () => $this->notifier->staff($request));
        }
    }

    private function event(RecordRequest $request, ?User $user, string $action, ?string $from = null, ?string $to = null, ?string $remarks = null, ?int $itemId = null): void
    {
        $request->events()->create(['user_id' => $user?->id, 'item_id' => $itemId, 'action' => $action, 'from_status' => $from, 'to_status' => $to, 'remarks' => $remarks]);
    }
}
