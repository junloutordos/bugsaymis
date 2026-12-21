<?php

namespace App\Services;

use App\Models\EmployeeFunction;
use App\Models\EmployeeFunctionRequest;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Mail\EmployeeFunctionRequestMail;
use App\Services\IPCRV2\IpcrV2GenerationService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * An employee asks to add or remove a Core/Support function on their IPCR; the rater (or a head in scope) decides.
 * Every refusal is a ValidationException on the "request" key with a plain sentence; a wrong person gets a 403.
 */
class EmployeeFunctionRequestService
{
    public function __construct(
        private EmployeeFunctionMutator $mutator,
        private IpcrV2WorkflowService $workflow,
        private EmployeeFunctionAccess $access,
    ) {}

    // ── Filing ────────────────────────────────────────────────────────────────

    public function fileAdd(User $employee, IpcrV2Record $ipcr, string $type, string $label, ?string $outcome, array $planIds, string $reason): EmployeeFunctionRequest
    {
        $this->assertCanFile($employee, $ipcr);
        $label = $this->clean($label);
        $reason = $this->clean($reason);
        $planIds = array_values(array_unique(array_map('intval', $planIds)));

        if (! in_array($type, [EmployeeFunction::TYPE_CORE, EmployeeFunction::TYPE_SUPPORT], true)) {
            $this->fail('Choose whether this is a Core or a Support function.');
        }
        if ($label === '' || mb_strlen($label) > 255) {
            $this->fail('Enter the function name (up to 255 characters).');
        }
        if ($reason === '' || mb_strlen($reason) > 1000) {
            $this->fail('Tell your rater why this function belongs on your IPCR.');
        }
        $this->assertPlansExist($planIds, 'Choose at least one Work Distribution Plan; it brings the success indicator.');

        $key = $this->key($label);
        $hasPending = EmployeeFunctionRequest::pending()->where('user_id', $employee->id)
            ->where('action', EmployeeFunctionRequest::ACTION_ADD)->where('function_type', $type)->get()
            ->contains(fn ($r) => $this->key((string) $r->label) === $key);
        if ($hasPending) {
            $this->fail('You already have a waiting request to add this function.');
        }
        $has = EmployeeFunction::where('user_id', $employee->id)->where('function_type', $type)->pluck('label')
            ->contains(fn ($l) => $this->key((string) $l) === $key);
        if ($has) {
            $this->fail('This function is already on your IPCR.');
        }

        return $this->filed(EmployeeFunctionRequest::create([
            'user_id' => $employee->id, 'ipcr_v2_id' => $ipcr->id, 'action' => EmployeeFunctionRequest::ACTION_ADD,
            'function_type' => $type, 'label' => $label, 'output_outcome' => $outcome ? trim($outcome) : null,
            'work_distribution_plan_ids' => $planIds, 'reason' => $reason, 'status' => EmployeeFunctionRequest::STATUS_PENDING,
        ]));
    }

    public function fileRemove(User $employee, IpcrV2Record $ipcr, EmployeeFunction $function, string $reason): EmployeeFunctionRequest
    {
        $this->assertCanFile($employee, $ipcr);
        abort_unless($function->user_id === $employee->id, 403, 'That function is not yours.');
        $reason = $this->clean($reason);

        if ($lock = $this->lockReason($function)) {
            $this->fail("This function comes from your assignment, so it can only be changed there ({$lock}).");
        }
        if ($reason === '' || mb_strlen($reason) > 1000) {
            $this->fail('Tell your rater why this function should come off your IPCR.');
        }
        if (EmployeeFunctionRequest::pending()->where('action', EmployeeFunctionRequest::ACTION_REMOVE)->where('employee_function_id', $function->id)->exists()) {
            $this->fail('You already have a waiting request to remove this function.');
        }

        return $this->filed(EmployeeFunctionRequest::create([
            'user_id' => $employee->id, 'ipcr_v2_id' => $ipcr->id, 'action' => EmployeeFunctionRequest::ACTION_REMOVE,
            'function_type' => $function->function_type, 'label' => $function->label, 'employee_function_id' => $function->id,
            'reason' => $reason, 'status' => EmployeeFunctionRequest::STATUS_PENDING,
        ]));
    }

    public function withdraw(User $employee, EmployeeFunctionRequest $request): void
    {
        abort_unless($request->user_id === $employee->id, 403, 'You can only withdraw your own request.');
        if (! $request->isPending()) {
            $this->fail('Only a request that is still pending can be withdrawn.');
        }
        $request->update(['status' => EmployeeFunctionRequest::STATUS_CANCELLED]);
        $this->audit($request, 'cancelled');
    }

    // ── Deciding ──────────────────────────────────────────────────────────────

    public function approve(User $actor, EmployeeFunctionRequest $request, ?array $planIds = null): void
    {
        DB::transaction(function () use ($actor, $request, $planIds) {
            $r = $this->lockPending($actor, $request);
            $ipcr = $r->ipcr;
            if (! $ipcr || ! $ipcr->targetsEditable()) {
                $this->fail('The IPCR has moved on, so this change can no longer be applied. Decline it, or ask the employee to file it again after the IPCR is returned.');
            }
            $employee = $r->employee;

            if ($r->action === EmployeeFunctionRequest::ACTION_ADD) {
                $plans = array_values(array_unique(array_map('intval', $planIds ?? ($r->work_distribution_plan_ids ?? []))));
                $this->assertPlansExist($plans, 'One of the chosen Work Distribution Plans no longer exists. Change the plan, then approve.');
                $key = $this->key((string) $r->label);
                if (EmployeeFunction::where('user_id', $employee->id)->where('function_type', $r->function_type)->pluck('label')->contains(fn ($l) => $this->key((string) $l) === $key)) {
                    $this->fail('This function is already on the IPCR, so there is nothing to add. Decline the request.');
                }

                $this->mutator->create($employee, $actor->id, [
                    'function_type' => $r->function_type, 'label' => $r->label, 'output_outcome' => $r->output_outcome,
                    'weight_percent' => null, 'weight_mode' => 'auto',
                ], $plans);

                try {
                    app(IpcrV2GenerationService::class)->syncNewFunctions($ipcr);
                } catch (ValidationException $e) {
                    $this->fail('The function could not be added because the IPCR weights do not add up yet: ' . collect($e->errors())->flatten()->first());
                }
                $r->approved_plan_ids = $plans;
            } else {
                $function = $r->employeeFunction;
                if (! $function) {
                    $this->fail('That function is already gone from the employee, so there is nothing to remove. Decline the request.');
                }
                $this->mutator->delete($function);
            }

            $r->fill(['status' => EmployeeFunctionRequest::STATUS_APPROVED, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
        });
        $request->refresh();
        $this->audit($request, 'approved');
        $this->notifyEmployee($request, 'Your request to ' . $this->what($request) . ' was approved.');
    }

    public function decline(User $actor, EmployeeFunctionRequest $request, string $note): void
    {
        $note = $this->clean($note);
        if ($note === '' || mb_strlen($note) > 1000) {
            $this->fail('Give the employee a reason for declining.');
        }

        DB::transaction(function () use ($actor, $request, $note) {
            $r = $this->lockPending($actor, $request);
            $r->fill(['status' => EmployeeFunctionRequest::STATUS_DECLINED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note])->save();
        });
        $request->refresh();
        $this->audit($request, 'declined');
        $this->notifyEmployee($request, 'Your request to ' . $this->what($request) . ' was declined.', $request->decision_note);
    }

    public function canDecide(User $actor, EmployeeFunctionRequest $request): bool
    {
        if ($actor->id === $request->user_id) {
            return false;
        }
        $employee = $request->employee ?? User::find($request->user_id);
        if (! $employee) {
            return false;
        }
        if ($request->ipcr && $this->workflow->canManage($actor, $request->ipcr)) {
            return true;
        }

        return $this->access->canManage($actor, $employee);
    }

    // ── Reading ───────────────────────────────────────────────────────────────

    /** The rater who will see the request: the chain's immediate supervisor, else the Campus Director. */
    public function approverFor(User $employee): ?User
    {
        return app(IPCRWorkflowService::class)->immediateSupervisorFor($employee) ?? User::havingRole('OCD')->first();
    }

    /** Why a function cannot be removed by request, or null when it can. */
    public function lockReason(EmployeeFunction $function): ?string
    {
        if ($function->source_type !== EmployeeFunction::SOURCE_LOAD_ASSIGNMENT || ! $function->sync_source_key) {
            return null;
        }

        return str_starts_with($function->sync_source_key, 'committee_assignment:') ? 'From your committee assignment' : 'From your teaching load';
    }

    /** What a decider needs to see one request: the plans it brings, the weight effect, and who asked why. */
    public function cardFor(EmployeeFunctionRequest $r): array
    {
        $isAdd = $r->action === EmployeeFunctionRequest::ACTION_ADD;
        $plans = WorkDistributionPlan::whereIn('id', $r->work_distribution_plan_ids ?? [])->get(['id', 'success_indicator'])
            ->map(fn ($p) => ['id' => $p->id, 'success_indicator' => $p->success_indicator])->all();

        return [
            'id' => $r->id,
            'type' => 'employee_function_requests',
            'reference_no' => "#{$r->id}",
            'summary' => ($isAdd ? 'Add' : 'Remove') . " \"{$r->label}\" (" . ucfirst((string) $r->function_type) . ')',
            'reason' => $r->reason,
            'requester_name' => $r->employee?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'extra' => ['plans' => $plans, 'preview' => $this->preview($r), 'is_add' => $isAdd],
        ];
    }

    /** The waiting requests on one IPCR that this person may decide, as cards. */
    public function cardsFor(User $actor, IpcrV2Record $ipcr): array
    {
        return EmployeeFunctionRequest::pending()->where('ipcr_v2_id', $ipcr->id)->with(['employee:id,name', 'ipcr', 'employeeFunction'])
            ->oldest('id')->get()
            ->filter(fn ($r) => $this->canDecide($actor, $r))
            ->map(fn ($r) => $this->cardFor($r))->values()->all();
    }

    /** @return array{rows: array, total: float, keeps_accomplishments: bool} */
    public function preview(EmployeeFunctionRequest $request): array
    {
        if ($request->action === EmployeeFunctionRequest::ACTION_ADD) {
            return FunctionWeightBalancer::preview($request->user_id, (string) $request->function_type, null, (string) $request->label) + ['keeps_accomplishments' => false];
        }

        $function = $request->employeeFunction;
        if (! $function) {
            return ['rows' => [], 'total' => 0.0, 'keeps_accomplishments' => false];
        }
        $hasData = fn ($model) => $model::where('employee_function_id', $function->id)->whereNotNull('actual_accomplishment')->where('actual_accomplishment', '<>', '')->exists();

        return FunctionWeightBalancer::preview($request->user_id, $function->function_type, $function->id, null)
            + ['keeps_accomplishments' => $hasData(IpcrV2CoreItem::class) || $hasData(IpcrV2SupportItem::class)];
    }

    // ── Notices and audit (never allowed to undo a decision that already happened) ─────────────────

    private function filed(EmployeeFunctionRequest $request): EmployeeFunctionRequest
    {
        $this->audit($request, 'filed');
        $employee = $request->employee ?? User::find($request->user_id);
        $approver = $employee ? $this->approverFor($employee) : null;
        if ($approver) {
            $this->send($approver, $request, "{$employee->name} asks to " . $this->what($request) . '.', $request->reason, route('approvals.inbox'));
        }

        return $request;
    }

    private function notifyEmployee(EmployeeFunctionRequest $request, string $headline, ?string $remarks = null): void
    {
        $employee = $request->employee ?? User::find($request->user_id);
        if ($employee) {
            $this->send($employee, $request, $headline, $remarks, $request->ipcr_v2_id ? route('employee-ipcr-v2.show', $request->ipcr_v2_id) : route('employee-ipcr-v2.index'));
        }
    }

    private function send(User $recipient, EmployeeFunctionRequest $request, string $headline, ?string $remarks, string $url): void
    {
        try {
            NotificationService::notifyUser($recipient, 'IPCR V2', 'Function request: ' . $request->label, $headline, $url, $remarks);
            Mail::to($recipient->email)->queue(new EmployeeFunctionRequestMail($request, $recipient, $headline, $remarks));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function audit(EmployeeFunctionRequest $request, string $verb): void
    {
        try {
            AuditLogger::log([
                'action' => "ipcr.function_request.{$verb}",
                'auditable_type' => EmployeeFunctionRequest::class,
                'auditable_id' => $request->id,
                'new_values' => ['label' => $request->label, 'request' => $request->action, 'status' => $request->status],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function what(EmployeeFunctionRequest $request): string
    {
        return ($request->action === EmployeeFunctionRequest::ACTION_ADD ? 'add' : 'remove') . " \"{$request->label}\"";
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    private function assertCanFile(User $employee, IpcrV2Record $ipcr): void
    {
        abort_unless($ipcr->user_id === $employee->id, 403, 'You can only file requests on your own IPCR.');
        if (! $ipcr->targetsEditable()) {
            $this->fail('Functions can only be changed while your targets are still being prepared. Ask your rater to return the IPCR first.');
        }
    }

    private function lockPending(User $actor, EmployeeFunctionRequest $request): EmployeeFunctionRequest
    {
        $r = EmployeeFunctionRequest::with(['employee', 'ipcr.period', 'employeeFunction'])->lockForUpdate()->findOrFail($request->id);
        if (! $r->isPending()) {
            $this->fail('This request was already decided.');
        }
        abort_unless($this->canDecide($actor, $r), 403, "You cannot decide this employee's request.");

        return $r;
    }

    private function assertPlansExist(array $planIds, string $message): void
    {
        if ($planIds === [] || WorkDistributionPlan::whereIn('id', $planIds)->count() !== count($planIds)) {
            $this->fail($message);
        }
    }

    private function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function key(string $label): string
    {
        return mb_strtolower($this->clean($label));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['request' => $message]);
    }
}
