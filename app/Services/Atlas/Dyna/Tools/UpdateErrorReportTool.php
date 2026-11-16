<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\ErrorReport;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\ErrorReportService;
use App\Services\Impersonation\ImpersonationService;

/** MIS team only: updates an error report's status, priority or action taken, as the review page does (the reporter is notified). */
class UpdateErrorReportTool implements DynaActionTool
{
    public function name(): string { return 'update_error_report'; }

    public function description(): string
    {
        return 'For the MIS team: updates an error report (by number, e.g. ERR-2026-0190): status (open, in_progress, resolved), '
             . 'priority (low, medium, high, critical) and/or the action taken note. The reporter is notified when the status '
             . 'moves or a note is added. The user confirms first.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['report_no'],
            'properties' => [
                'report_no' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['open', 'in_progress', 'resolved']],
                'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
                'action_taken' => ['type' => 'string', 'description' => 'The note the reporter will see, up to 5000 characters.'],
            ],
        ];
    }

    public function risk(): string { return 'medium'; }

    public function alwaysTap(): bool { return false; }

    public function execute(User $user, array $input): array
    {
        return app(DynaActionService::class)->propose($user, $this, $input);
    }

    public function preview(User $user, array $input): array
    {
        [$r, $data] = $this->resolve($user, $input);

        return [
            'title' => 'Update '.$r->report_no,
            'rows' => array_values(array_filter([
                ['label' => 'Report', 'value' => $r->report_no.' · '.$r->title],
                isset($data['status']) ? ['label' => 'Status', 'value' => str_replace('_', ' ', $r->status).' → '.str_replace('_', ' ', $data['status'])] : null,
                isset($data['priority']) ? ['label' => 'Priority', 'value' => $r->priority.' → '.$data['priority']] : null,
                isset($data['action_taken']) ? ['label' => 'Note to reporter', 'value' => $data['action_taken']] : null,
            ])),
            'warnings' => ['The reporter is notified of status changes and notes.'],
        ];
    }

    public function commit(User $user, array $input): array
    {
        [$r, $data] = $this->resolve($user, $input);
        app(ErrorReportService::class)->applyManagerUpdate($r, $data, $user->id);

        return ['report_no' => $r->report_no, 'status' => $r->fresh()->status];
    }

    /** @return array{0:ErrorReport,1:array<string,string>} */
    private function resolve(User $user, array $input): array
    {
        if (app(ImpersonationService::class)->isActive(request())) {
            throw new DynaActionException('Read-only while viewing as another user.');
        }
        if (! ($user->isSuperAdmin() || $user->hasPermission('error-reports.manage'))) {
            throw new DynaActionException('Only the MIS team can update error reports.');
        }

        $r = ErrorReport::where('report_no', strtoupper(trim((string) ($input['report_no'] ?? ''))))->first()
            ?? throw new DynaActionException("I couldn't find that error report.");

        $data = [];
        if (isset($input['status'])) {
            in_array($input['status'], ['open', 'in_progress', 'resolved'], true) || throw new DynaActionException('The status must be open, in progress or resolved.');
            $data['status'] = $input['status'];
        }
        if (isset($input['priority'])) {
            in_array($input['priority'], ['low', 'medium', 'high', 'critical'], true) || throw new DynaActionException('The priority must be low, medium, high or critical.');
            $data['priority'] = $input['priority'];
        }
        if (isset($input['action_taken'])) {
            $note = trim((string) $input['action_taken']);
            mb_strlen($note) <= 5000 || throw new DynaActionException('The note is too long (5000 characters at most).');
            $data['action_taken'] = $note;
        }
        $data || throw new DynaActionException('Tell me what to change: the status, the priority or a note.');

        return [$r, $data];
    }
}
