<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\DynaTool;
use Illuminate\Support\Facades\Log;

class DynaToolRegistry
{
    /** @var array<string, DynaTool> */
    private array $tools;

    /** Set on forUser() copies: the user the copy was filtered for, and the full tool set it came from. */
    private ?int $scopedTo = null;

    /** @var array<string, DynaTool> */
    private array $all = [];

    /** @param DynaTool[] $tools */
    public function __construct(array $tools)
    {
        $this->tools = collect($tools)->keyBy(fn (DynaTool $t) => $t->name())->all();
    }

    public function tool(string $name): ?DynaTool
    {
        return $this->tools[$name] ?? $this->all[$name] ?? null;
    }

    /** @return DynaTool[] the registered tools that change data */
    public function actionTools(): array
    {
        return array_values(array_filter($this->tools ?: $this->all, fn (DynaTool $t) => $t instanceof \App\Services\Atlas\Dyna\Actions\DynaActionTool));
    }

    /** @return string[] */
    public function toolNames(): array
    {
        return array_keys($this->tools);
    }

    /** True when $user may use the named tool, per config/dyna.php (missing entry = denied). */
    public function allows(User $user, string $name): bool
    {
        $entry = config('dyna.tool_access.'.$name);

        if (! is_array($entry)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $permissions = $entry['permissions'] ?? [];
        $roles = $entry['roles'] ?? [];

        if (! $permissions && ! $roles) {
            return true;
        }

        return ($permissions && $user->hasAnyPermission($permissions))
            || ($roles && $user->hasAnyRole($roles));
    }

    /**
     * A copy holding only the tools $user may use. The model never sees the rest, and execute()
     * on the copy still re-checks, so a made-up or remembered tool name cannot run.
     */
    public function forUser(User $user): self
    {
        $copy = new self([]);
        $copy->tools = collect($this->tools)->filter(fn (DynaTool $t) => $this->allows($user, $t->name()))->all();
        $copy->scopedTo = $user->id;
        $copy->all = $this->tools;

        return $copy;
    }

    public function toBedrockToolConfig(): array
    {
        return [
            'tools' => collect($this->tools)->values()->map(fn (DynaTool $t) => [
                'toolSpec' => [
                    'name' => $t->name(),
                    'description' => $t->description(),
                    'inputSchema' => ['json' => $this->asJsonSchemaObject($t->inputSchema())],
                ],
            ])->all(),
        ];
    }

    /**
     * A PHP empty array encodes as [] but a JSON Schema's "properties" must be an object ({}); Bedrock rejects the whole request
     * otherwise, for every question. Tools with no inputs declare 'properties' => [], so normalise it here once.
     */
    private function asJsonSchemaObject(array $schema): array
    {
        if (array_key_exists('properties', $schema) && $schema['properties'] === []) {
            $schema['properties'] = (object) [];
        }

        return $schema;
    }

    public function execute(string $name, array $input, User $user): array
    {
        $known = isset($this->tools[$name]) || isset($this->all[$name]);

        if (! $known) {
            // The model can name a tool that does not exist; that must not fail the whole turn.
            return ['error' => "I don't have a tool called {$name}."];
        }

        // Fail closed on every registry, filtered or not: the acting user must be allowed the tool, and a
        // filtered copy only ever runs for the user it was built for.
        if (! isset($this->tools[$name])
            || ! $this->allows($user, $name)
            || ($this->scopedTo !== null && $this->scopedTo !== $user->id)) {
            return ['error' => "This isn't available for your role."];
        }

        try {
            return $this->tools[$name]->execute($user, $input);
        } catch (\Throwable $e) {
            // A tool exception must never crash the whole chat turn — it's caught here so
            // Bedrock gets a valid tool result and the model can tell the user plainly that
            // this specific piece of data couldn't be retrieved, instead of the request
            // 500ing with no answer at all. Logged so failures are visible in CloudWatch
            // proactively rather than only being found after a user complaint.
            Log::error('Dyna tool execution failed', [
                'tool' => $name,
                'input' => $input,
                'user_id' => $user->id,
                'exception' => $e,
            ]);

            return ['error' => 'This data could not be retrieved right now.'];
        }
    }
}
