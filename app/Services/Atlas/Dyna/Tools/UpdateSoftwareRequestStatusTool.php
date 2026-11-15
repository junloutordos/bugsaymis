<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\Atlas\Dyna\Tools\Concerns\GuardsSoftwareRequestActions;
use App\Services\SoftwareRequests\SoftwareRequestService;
use Illuminate\Validation\ValidationException;

/** Reviewers only: moves a decided request along (in development, released, deferred, declined, reopened), as the review page does. */
class UpdateSoftwareRequestStatusTool implements DynaActionTool
{
    use GuardsSoftwareRequestActions;

    public function name(): string { return 'update_software_request_status'; }

    public function description(): string
    {
        return 'For software request reviewers: moves an already-approved request to another status the module allows '
             . '(in_development, released, deferred, declined, or back to approved/submitted), with a note where one is required. '
             . 'It cannot approve a new request, which needs a plan on the review page. Always needs a tap on the confirmation card.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['request_no', 'status'],
            'properties' => [
                'request_no' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['in_development', 'released', 'deferred', 'declined', 'approved', 'submitted']],
                'note' => ['type' => 'string', 'description' => 'Required when deferring, declining, reopening or pulling back.'],
            ],
        ];
    }

    public function risk(): string { return 'high'; }

    public function alwaysTap(): bool { return true; }

    public function execute(User $user, array $input): array
    {
        return app(DynaActionService::class)->propose($user, $this, $input);
    }

    public function preview(User $user, array $input): array
    {
        [$r, $to, $note] = $this->resolve($user, $input);

        return [
            'title' => 'Change status of '.$r->request_no,
            'rows' => array_values(array_filter([
                ['label' => 'Request', 'value' => $r->request_no.' · '.$r->title],
                ['label' => 'From', 'value' => str_replace('_', ' ', $r->status)],
                ['label' => 'To', 'value' => str_replace('_', ' ', $to)],
                $note ? ['label' => 'Note', 'value' => $note] : null,
            ])),
            'warnings' => ['The requester is notified of this change.'],
        ];
    }

    public function commit(User $user, array $input): array
    {
        [$r, $to, $note] = $this->resolve($user, $input);

        try {
            app(SoftwareRequestService::class)->updateStatus($r, $user, $to, $note);
        } catch (ValidationException $e) {
            throw new DynaActionException(collect($e->errors())->flatten()->first() ?: 'That change is not allowed.');
        } catch (\DomainException $e) {
            throw new DynaActionException($e->getMessage());
        }

        return ['request_no' => $r->request_no, 'status' => $to];
    }

    /** @return array{0:SoftwareRequest,1:string,2:?string} */
    private function resolve(User $user, array $input): array
    {
        $this->guardEmployee($user);
        if (! $this->isReviewer($user)) {
            throw new DynaActionException('Only software request reviewers can change a request\'s status.');
        }

        $r = $this->visibleRequest($user, (string) ($input['request_no'] ?? ''));
        $to = (string) ($input['status'] ?? '');
        $note = trim((string) ($input['note'] ?? '')) ?: null;
        $rule = collect(app(SoftwareRequestService::class)->allowedTransitions($r->status))->firstWhere('status', $to);

        if (! $rule) {
            throw new DynaActionException('A request that is '.str_replace('_', ' ', $r->status).' cannot be moved to '.str_replace('_', ' ', $to).'.');
        }
        if ($rule['note_required'] && $note === null) {
            throw new DynaActionException('A note is required for this change. Ask the reviewer for it.');
        }

        return [$r, $to, $note];
    }
}
