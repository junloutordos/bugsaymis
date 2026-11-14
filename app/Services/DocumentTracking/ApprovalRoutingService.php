<?php

namespace App\Services\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Resolves who a routing step goes to — for types whose steps are approvals (Division Chief of the
 * filer, holders of a role, a named person) — previews the chain for the filing form, and writes the
 * routing rows when the document is filed.
 */
class ApprovalRoutingService
{
    public function hasApprovalSteps(DocumentType $type): bool
    {
        return $type->routingSteps->contains(fn ($s) => $s->step_kind === 'approval');
    }

    /**
     * @return array{receivers: Collection<int,User>, skipped: bool, problem: ?string}
     *   skipped = the only possible receiver is the filer (they cannot approve their own proposal)
     */
    public function resolveStep(DocumentTypeRoutingStep $step, User $filer): array
    {
        $mode = $step->receiver_mode ?: 'user';

        if ($mode === 'filer_division_chief') {
            $division = $filer->division;
            if (! $division) {
                return $this->problem('The filer has no division, so the Division Chief cannot be determined. Ask HR or MIS to set it.');
            }
            $chief = $division->divisionchief;
            if (! $chief || $chief->status === 'inactive') {
                return $this->problem("{$division->division_name} has no active Division Chief assigned. Ask HR or MIS to set it.");
            }

            return $chief->id === $filer->id ? $this->skipped() : $this->ok(collect([$chief]));
        }

        if ($mode === 'filer_division_chief_or_ocd') {
            $division = $filer->division;
            if (! $division) {
                return $this->problem('The filer has no division, so the Division Chief cannot be determined. Ask HR or MIS to set it.');
            }
            $chief = $division->divisionchief;
            if (! $chief || $chief->status === 'inactive') {
                return $this->problem("{$division->division_name} has no active Division Chief assigned. Ask HR or MIS to set it.");
            }
            if ($chief->id !== $filer->id) {
                return $this->ok(collect([$chief]));
            }

            // A Division Chief's own request has no chief above them in the division: the Campus Director (OCD) decides it.
            $holders = User::havingRole('OCD')->where('status', '<>', 'inactive')->get();
            $ocd = $holders->reject(fn ($u) => $u->id === $filer->id)->values();
            if ($ocd->isEmpty()) {
                // The Campus Director, as their own division's chief and the only OCD holder, has nobody above them.
                return $holders->isNotEmpty() ? $this->skipped() : $this->problem('Nobody holds the OCD role.');
            }

            return $this->ok($ocd);
        }

        if ($mode === 'filer_academic_unit_head') {
            $head = app(\App\Services\PerformanceManagement\IPCRWorkflowService::class)->academicUnitHeadFor($filer);
            if ($head && $head->id === $filer->id) {
                return $this->skipped();
            }
            if (! $head) {
                // A Division Chief, or anyone who heads a current academic unit, has no unit head above them: the step does not apply.
                $syId = \App\Models\FacultyLoading\SchoolYear::where('is_current', true)->value('id');
                $heads = \App\Models\Division::where('division_chief_id', $filer->id)->exists()
                    || ($syId && \App\Models\FacultyLoading\AcademicUnit::active()->where('school_year_id', $syId)->where('head_user_id', $filer->id)->exists());

                return $heads
                    ? $this->skipped()
                    : $this->problem('No Academic Unit Head is set for your unit. Ask the person who manages Academic Units in Faculty Loading setup to assign one.');
            }
            if ($head->status === 'inactive') {
                return $this->problem('Your Academic Unit Head is inactive. Ask the person who manages Academic Units in Faculty Loading setup to update it.');
            }

            return $this->ok(collect([$head]));
        }

        if ($mode === 'role' || (! $step->assigned_user_id && $step->role_name)) {
            $holders = User::havingRole($step->role_name)->where('status', '<>', 'inactive')->get();
            $others = $holders->reject(fn ($u) => $u->id === $filer->id)->values();
            if ($others->isEmpty()) {
                return $holders->isNotEmpty() ? $this->skipped() : $this->problem("Nobody holds the {$step->role_name} role.");
            }

            return $this->ok($others);
        }

        $user = $step->assigned_user_id ? User::find($step->assigned_user_id) : null;
        if (! $user || $user->status === 'inactive') {
            return $this->problem('This step has no active person assigned.');
        }

        return $user->id === $filer->id ? $this->skipped() : $this->ok(collect([$user]));
    }

    /**
     * The chain as the filing form shows it.
     *
     * @return list<array{order:int,kind:string,label:string,receivers:list<array{id:int,name:string}>,skipped:bool,problem:?string}>
     */
    public function preview(DocumentType $type, User $filer): array
    {
        return $type->routingSteps->sortBy('step_order')->values()->map(function ($step) use ($filer) {
            $r = $this->resolveStep($step, $filer);

            return [
                'order'     => (int) $step->step_order,
                'kind'      => $step->step_kind ?: 'action',
                'label'     => $step->decision_label ?: $step->action_required,
                'receivers' => $r['receivers']->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all(),
                'skipped'   => $r['skipped'],
                'problem'   => $r['problem'],
            ];
        })->all();
    }

    /** Refuses to file when any step of an approval chain cannot be resolved (never leaves a document stuck). */
    public function assertFileable(DocumentType $type, User $filer): void
    {
        if (! $this->hasApprovalSteps($type)) {
            return;
        }
        $problems = collect($this->preview($type, $filer))->filter(fn ($s) => $s['problem'])
            ->map(fn ($s) => "Step {$s['order']} ({$s['label']}): {$s['problem']}");

        if ($problems->isNotEmpty()) {
            throw ValidationException::withMessages(['document_type_id' => $problems->implode(' ')]);
        }
    }

    /** Writes one routing row per receiver per step: the first live step Pending, later ones Queued, skipped ones recorded. */
    public function createRoutings(Document $doc, DocumentType $type, User $filer): void
    {
        $steps = $type->routingSteps->sortBy('step_order')->values();
        $resolved = $steps->map(fn ($s) => [$s, $this->resolveStep($s, $filer)]);
        $lastLive = $resolved->keys()->filter(fn ($i) => ! $resolved[$i][1]['skipped'])->last();
        $activated = false;
        $holderId = null;

        foreach ($resolved as $i => [$step, $r]) {
            $base = [
                'document_id' => $doc->id,
                'sequence'    => $step->step_order,
                'sender_id'   => $filer->id,
                'instructions' => $step->action_required,
                'step_kind'   => $step->step_kind ?: 'action',
                'step_label'  => $step->decision_label ?: null,
            ];

            if ($r['skipped']) {
                DocumentRouting::create($base + [
                    'receiver_id' => $filer->id, 'status' => 'Skipped', 'decision' => 'skipped',
                    'action_taken' => 'Skipped: the filer is the only possible receiver of this step.', 'is_terminal' => false,
                ]);
                continue;
            }

            $live = ! $activated;
            foreach ($r['receivers'] as $recv) {
                DocumentRouting::create($base + [
                    'receiver_id' => $recv->id,
                    'status'      => $live ? 'Pending' : 'Queued',
                    'due_at'      => $live ? now()->addHours($step->lead_time_hours) : null,
                    'is_terminal' => $i === $lastLive,
                ]);
                $holderId ??= $live ? $recv->id : null;
            }
            $activated = true;
        }

        $doc->update(['current_holder_id' => $holderId]);
    }

    private function ok(Collection $receivers): array
    {
        return ['receivers' => $receivers, 'skipped' => false, 'problem' => null];
    }

    private function skipped(): array
    {
        return ['receivers' => collect(), 'skipped' => true, 'problem' => null];
    }

    private function problem(string $message): array
    {
        return ['receivers' => collect(), 'skipped' => false, 'problem' => $message];
    }
}
