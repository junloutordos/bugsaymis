<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionException;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;
use App\Services\Atlas\Dyna\Tools\Concerns\GuardsSoftwareRequestActions;
use App\Services\SoftwareRequests\SoftwareRequestService;

/** Adds a comment to a software request the person owns (or, for reviewers, any request), like the request page does. */
class CommentOnSoftwareRequestTool implements DynaActionTool
{
    use GuardsSoftwareRequestActions;

    public function name(): string { return 'comment_on_software_request'; }

    public function description(): string
    {
        return 'Adds a comment to a software request (by number, e.g. SWR-2026-0049) the user owns, for example to answer a '
             . 'reviewer\'s question. Answering a "needs info" request sends it back for review. The user confirms first.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['request_no', 'body'],
            'properties' => [
                'request_no' => ['type' => 'string', 'description' => 'For example SWR-2026-0049.'],
                'body' => ['type' => 'string', 'description' => 'The comment, up to 2000 characters.'],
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
        [$r, $body] = $this->resolve($user, $input);

        return [
            'title' => 'Comment on '.$r->request_no,
            'rows' => [['label' => 'Request', 'value' => $r->request_no.' · '.$r->title], ['label' => 'Comment', 'value' => $body]],
            'warnings' => $r->status === 'needs_info' && $r->user_id === $user->id ? ['This answers the reviewer and sends the request back for review.'] : [],
        ];
    }

    public function commit(User $user, array $input): array
    {
        $this->guardEmployee($user);
        [$r, $body] = $this->resolve($user, $input);
        app(SoftwareRequestService::class)->addRequesterComment($r, $user, $body);

        return ['request_no' => $r->request_no];
    }

    /** @return array{0:\App\Models\SoftwareRequest,1:string} */
    private function resolve(User $user, array $input): array
    {
        $r = $this->visibleRequest($user, (string) ($input['request_no'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 2000) {
            throw new DynaActionException('The comment must be between 1 and 2000 characters.');
        }

        return [$r, $body];
    }
}
