<?php

namespace App\Services\Atlas\Dyna\Actions;

use App\Models\Atlas\DynaPendingAction;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaAccess;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Preview -> confirm -> commit for every Dyna action, with audit. The only code path that commits an action. */
class DynaActionService
{
    private const TTL_MINUTES = 10;

    private ?int $conversationId = null;

    public function __construct(
        private readonly DynaToolRegistry $registry,
        private readonly DynaAccess $access,
    ) {}

    /** Set by the orchestrator so proposed actions are linked to the chat they came from. */
    public function forConversation(?int $conversationId): self
    {
        $this->conversationId = $conversationId;

        return $this;
    }

    /** @return array{pending_action_id:string, preview:array, needs_confirmation:true}|array{pending_action_id:string, committed:true, result:array} */
    public function propose(User $user, DynaActionTool $tool, array $input): array
    {
        try {
            $preview = $tool->preview($user, $input);
        } catch (DynaActionException $e) {
            return ['error' => $e->getMessage()];
        }

        $pending = DynaPendingAction::create([
            'user_id' => $user->id,
            'conversation_id' => $this->conversationId,
            'tool' => $tool->name(),
            'input' => $input,
            'preview' => $preview,
            'risk' => $tool->risk(),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        if ($this->access->confirmMode($user) === 'auto' && $tool->risk() === 'low' && ! $tool->alwaysTap()) {
            $done = $this->confirm($user, $pending->id, 'auto');

            return isset($done['result'])
                ? ['pending_action_id' => $pending->id, 'committed' => true, 'result' => $done['result']]
                : ['pending_action_id' => $pending->id, 'error' => $done['error'] ?? 'That could not be done.'];
        }

        return ['pending_action_id' => $pending->id, 'preview' => $preview, 'needs_confirmation' => true];
    }

    /**
     * @param  'tap'|'voice'|'auto'  $via
     * @return array{status:string, result?:array, error?:string}
     *
     * @throws DynaActionException when this confirmation is not allowed (expired, or needs a tap)
     */
    public function confirm(User $user, string $id, string $via): array
    {
        return DB::transaction(function () use ($user, $id, $via) {
            $pending = DynaPendingAction::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);

            if ($pending->status !== 'pending') {
                return ['status' => $pending->status];
            }

            if ($pending->expires_at->isPast()) {
                $pending->update(['status' => 'expired']);

                throw new DynaActionException('This confirmation expired. Ask Dyna again and confirm within 10 minutes.');
            }

            $tool = $this->registry->tool($pending->tool);
            if (! $tool instanceof DynaActionTool || ! $this->registry->allows($user, $pending->tool)) {
                throw new DynaActionException("This isn't available for your role.");
            }

            $this->assertConfirmationAllowed($user, $tool, $via);

            try {
                $result = $tool->commit($user, $pending->input);
            } catch (\Throwable $e) {
                $message = $e instanceof DynaActionException
                    ? $e->getMessage()
                    : "That couldn't be done right now. Nothing was changed.";
                if (! $e instanceof DynaActionException) {
                    Log::error('Dyna action failed', ['tool' => $pending->tool, 'user_id' => $user->id, 'exception' => $e]);
                }

                $pending->update(['status' => 'failed', 'result' => ['error' => $message]]);
                $this->audit('dyna.action.failed', $pending, $via, ['error' => $message]);

                return ['status' => 'failed', 'error' => $message];
            }

            $pending->update(['status' => 'confirmed', 'confirmed_via' => $via, 'result' => $result]);
            $this->audit('dyna.action.confirmed', $pending, $via, $result);

            return ['status' => 'confirmed', 'result' => $result];
        });
    }

    /** @return array{status:string} */
    public function cancel(User $user, string $id): array
    {
        // Same row lock as confirm(): a cancel that races a confirm must not mark a committed action "cancelled".
        return DB::transaction(function () use ($user, $id) {
            $pending = DynaPendingAction::where('user_id', $user->id)->lockForUpdate()->findOrFail($id);

            if ($pending->status !== 'pending') {
                return ['status' => $pending->status];
            }

            $pending->update(['status' => 'cancelled']);
            $this->audit('dyna.action.cancelled', $pending, null, null);

            return ['status' => 'cancelled'];
        });
    }

    /** Approvals/money/signatures need a tap always; a spoken or automatic confirm needs the user's own setting. */
    private function assertConfirmationAllowed(User $user, DynaActionTool $tool, string $via): void
    {
        if ($via === 'tap') {
            return;
        }

        if ($tool->alwaysTap()) {
            throw new DynaActionException('This one needs a tap on the confirmation card.');
        }

        $mode = $this->access->confirmMode($user);
        $allowed = $via === 'voice' ? in_array($mode, ['voice', 'auto'], true) : $mode === 'auto';

        if (! $allowed) {
            throw new DynaActionException('Please tap Confirm on the card to do this.');
        }
    }

    private function audit(string $action, DynaPendingAction $pending, ?string $via, ?array $result): void
    {
        AuditLogger::log([
            'user_id' => $pending->user_id,
            'action' => $action,
            'new_values' => [
                'tool' => $pending->tool,
                'input' => $pending->input,
                'via' => $via,
                'risk' => $pending->risk,
                'result' => $result,
                'pending_action_id' => $pending->id,
            ],
        ]);
    }
}
