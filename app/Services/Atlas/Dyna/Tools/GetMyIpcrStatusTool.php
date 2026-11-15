<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Facades\DB;

/** The signed-in person's own IPCR forms: period, stage and final rating. */
class GetMyIpcrStatusTool implements DynaTool
{
    use BuildsCards;

    public function name(): string { return 'get_my_ipcr_status'; }

    public function description(): string
    {
        return "Lists the user's OWN IPCR forms (individual performance commitment and review) with the rating period, the stage "
             . 'each is at (new target, for review, rated, approved by PMT...) and the final rating when there is one. Use it for '
             . '"what is the status of my IPCR". It only ever shows the signed-in person.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function execute(User $user, array $input): array
    {
        $rows = DB::table('employee_ipcrs')->where('user_id', $user->id)->orderByDesc('created_at')->limit(6)->get();

        if ($rows->isEmpty()) {
            return ['note' => 'You have no IPCR on record yet.'];
        }

        $table = $rows->map(fn ($r) => [
            'period' => $r->rating_period,
            'title' => $r->title,
            'status' => $r->status,
            'rating' => $r->final_numeric_rating !== null ? (float) $r->final_numeric_rating : null,
            'adjectival' => $r->final_adjectival_rating,
        ])->all();

        return [
            'count' => count($table),
            'definition' => 'Stages run from New Target, Targets Approved, For Review, Submitted for Rating, Rated and For PMT Review, to Approved by PMT. A final rating only exists once it is rated.',
            'ui' => [$this->tableCard('My IPCR', [
                ['key' => 'period', 'label' => 'Rating period'],
                ['key' => 'title', 'label' => 'Form'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'rating', 'label' => 'Final rating', 'format' => 'number'],
                ['key' => 'adjectival', 'label' => 'Rating'],
            ], $table, null, null, 'my-ipcr')],
        ];
    }
}
