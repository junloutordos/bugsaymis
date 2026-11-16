<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaDataCatalog;
use App\Services\Atlas\Dyna\DynaScope;

/** Finds the tables that hold a topic (for example "attendance" or "leave") so query_data can read them. Administrator and OCD only. */
class DescribeDataTool implements DynaTool
{
    public function name(): string { return 'describe_data'; }

    public function description(): string
    {
        return 'For the Administrator and OCD: finds the Atlas database tables and their readable columns for a topic, for example '
             . '"attendance", "leave", "procurement" or "enrollment". Use it when no specific tool answers the question, then call query_data. '
             . 'Secret columns are never listed. Columns marked private hold students\' personal details: never say their values aloud.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'required' => ['topic'], 'properties' => [
            'topic' => ['type' => 'string', 'description' => 'A word or two about what to look for.'],
        ]];
    }

    public function execute(User $user, array $input): array
    {
        if (app(DynaScope::class)->level($user) !== DynaScope::ALL) {
            return ['error' => 'Searching the whole system is for the Administrator and OCD. Ask me about a specific module instead.'];
        }

        $found = app(DynaDataCatalog::class)->search((string) ($input['topic'] ?? ''));
        if ($found === []) {
            return ['tables' => [], 'note' => 'No table matches that topic. Try a different word.'];
        }

        return ['tables' => $found, 'next' => 'Call query_data with one of these tables. Say which table and filters you used in the answer.'];
    }
}
