<?php

namespace App\Services\Atlas\Dyna\Actions;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\DynaTool;

/**
 * A Dyna tool that changes data. The model-facing execute() only PROPOSES the action (it must call
 * DynaActionService::propose); nothing is written until the user confirms and commit() runs.
 * Names must never read as a delete (guarded by a test); Dyna cannot delete business records.
 */
interface DynaActionTool extends DynaTool
{
    /** low | medium | high. Only 'low' can run without a confirmation tap, and only in the user's auto mode. */
    public function risk(): string;

    /** True for approvals, money and PIN/signature steps: always an on-screen tap, whatever the user's mode. */
    public function alwaysTap(): bool;

    /**
     * What the confirmation card shows: ['title' => string, 'rows' => [['label','value'], ...], 'warnings' => string[]].
     * Must apply the same rules the web UI applies and throw DynaActionException with the UI's message if the
     * action is not allowed, so a bad request is refused before the user is asked to confirm it.
     */
    public function preview(User $user, array $input): array;

    /**
     * Performs the change through the same service logic the web UI uses and returns a small JSON-safe summary.
     * Re-validates; throw DynaActionException (message shown to the user) when a rule rejects it now.
     */
    public function commit(User $user, array $input): array;
}
