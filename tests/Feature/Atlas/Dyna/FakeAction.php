<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\Actions\DynaActionTool;

/** A controllable action tool shared by the Dyna action tests. */
class FakeAction implements DynaActionTool
{
    public static int $commits = 0;

    public static ?\Throwable $failWith = null;

    public function __construct(private string $risk = 'medium', private bool $alwaysTap = false, private string $toolName = 'fake_action') {}

    public function name(): string { return $this->toolName; }
    public function description(): string { return 'fake'; }
    public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }
    public function risk(): string { return $this->risk; }
    public function alwaysTap(): bool { return $this->alwaysTap; }
    public function preview(User $user, array $input): array { return ['title' => 'Do the thing', 'rows' => [['label' => 'Who', 'value' => 'You']], 'warnings' => []]; }
    public function commit(User $user, array $input): array
    {
        if (self::$failWith) {
            throw self::$failWith;
        }
        self::$commits++;

        return ['done' => true];
    }
    public function execute(User $user, array $input): array { return app(DynaActionService::class)->propose($user, $this, $input); }
}
