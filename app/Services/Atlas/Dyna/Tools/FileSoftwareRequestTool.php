<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\Atlas\Dyna\Tools\Concerns\GuardsSoftwareRequestActions;
use App\Services\SoftwareRequests\SoftwareRequestService;

/** Files a software request for the signed-in employee, exactly as the form does (without attachments). */
class FileSoftwareRequestTool implements DynaActionTool
{
    use GuardsSoftwareRequestActions;

    public function name(): string { return 'file_software_request'; }

    public function description(): string
    {
        return 'Files a software request (a new module, an enhancement or a modification to an existing module) for the user. '
             . 'Ask for anything missing first: what they want and why, in at least 20 characters of description. The user '
             . 'confirms before it is filed, and reviewers are notified. Attachments cannot be added by Dyna; the request page can add them.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['type', 'title', 'description'],
            'properties' => [
                'type' => ['type' => 'string', 'enum' => SoftwareRequest::TYPES],
                'title' => ['type' => 'string', 'description' => 'Short title, up to 200 characters.'],
                'description' => ['type' => 'string', 'description' => 'What is needed, at least 20 characters.'],
                'justification' => ['type' => 'string', 'description' => 'Why it is needed (optional).'],
                'urgency' => ['type' => 'string', 'enum' => SoftwareRequest::URGENCIES],
                'affected_roles' => ['type' => 'string', 'description' => 'Who will use it (optional).'],
                'module_key' => ['type' => 'string', 'description' => 'The existing module, for an enhancement or modification (optional).'],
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
        $this->guardEmployee($user);
        $d = $this->clean($input);

        return [
            'title' => 'File a software request',
            'rows' => array_values(array_filter([
                ['label' => 'Type', 'value' => str_replace('_', ' ', $d['type'])],
                ['label' => 'Title', 'value' => $d['title']],
                ['label' => 'Description', 'value' => $d['description']],
                $d['justification'] ? ['label' => 'Why', 'value' => $d['justification']] : null,
                ['label' => 'Urgency', 'value' => $d['urgency']],
            ])),
            'warnings' => ['Reviewers are notified when this is filed.'],
        ];
    }

    public function commit(User $user, array $input): array
    {
        $this->guardEmployee($user);
        $created = app(SoftwareRequestService::class)->create($user, $this->clean($input), []);

        return ['request_no' => $created->request_no, 'url' => route('software-requests.show', $created)];
    }

    private function clean(array $in): array
    {
        $type = (string) ($in['type'] ?? '');
        $title = trim((string) ($in['title'] ?? ''));
        $description = trim((string) ($in['description'] ?? ''));
        $urgency = (string) ($in['urgency'] ?? 'normal');

        if (! in_array($type, SoftwareRequest::TYPES, true)) {
            throw new DynaActionException('The type must be new_module, enhancement or modification.');
        }
        if ($title === '' || mb_strlen($title) > 200) {
            throw new DynaActionException('Give the request a short title (up to 200 characters).');
        }
        if (mb_strlen($description) < 20 || mb_strlen($description) > 8000) {
            throw new DynaActionException('Describe what you need in at least 20 characters.');
        }
        if (! in_array($urgency, SoftwareRequest::URGENCIES, true)) {
            $urgency = 'normal';
        }

        return [
            'type' => $type, 'title' => $title, 'description' => $description, 'urgency' => $urgency,
            'justification' => isset($in['justification']) ? mb_substr(trim((string) $in['justification']), 0, 4000) ?: null : null,
            'affected_roles' => isset($in['affected_roles']) ? mb_substr(trim((string) $in['affected_roles']), 0, 1000) ?: null : null,
            'module_key' => isset($in['module_key']) ? mb_substr(trim((string) $in['module_key']), 0, 100) ?: null : null,
        ];
    }
}
