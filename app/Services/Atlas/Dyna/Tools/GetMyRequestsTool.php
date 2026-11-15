<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\Tools\Concerns\BuildsCards;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The signed-in person's own service requests across IT job, facility, vehicle and messengerial. */
class GetMyRequestsTool implements DynaTool
{
    use BuildsCards;

    private const LIMIT = 15;

    public function name(): string { return 'get_my_requests'; }

    public function description(): string
    {
        return "Lists the user's OWN requests across IT job, facility, vehicle and messengerial requests, newest first, with "
             . 'reference, what it is for and its status. Use it for "where is my request", "did my facility request get approved". '
             . 'It only ever shows the signed-in person.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function execute(User $user, array $input): array
    {
        $all = collect()
            ->merge($this->from('it_job_requests', 'user_id', $user, 'IT job', 'itjr_no', 'title'))
            ->merge($this->from('facility_requests', 'requestor_id', $user, 'Facility', 'reference_no', 'activity'))
            ->merge($this->from('vehicle_requests', 'requestor_id', $user, 'Vehicle', null, 'purpose'))
            ->merge($this->from('messengerial_requests', 'user_id', $user, 'Messengerial', 'reference_no', 'purpose'))
            ->sortByDesc('sort')->values();

        if ($all->isEmpty()) {
            return ['total' => 0, 'note' => 'You have no requests on record.'];
        }

        $rows = $all->take(self::LIMIT)->map(fn ($r) => collect($r)->except('sort')->all())->all();

        return [
            'total' => $all->count(),
            'count_by_status' => $all->countBy('status')->all(),
            'showing' => count($rows),
            'ui' => [$this->tableCard('My requests', [
                ['key' => 'type', 'label' => 'Type'],
                ['key' => 'reference', 'label' => 'Reference'],
                ['key' => 'about', 'label' => 'About'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'filed', 'label' => 'Filed', 'format' => 'date'],
            ], $rows, null, 'Newest first, across all request types', 'my-requests')],
        ];
    }

    private function from(string $table, string $ownerColumn, User $user, string $type, ?string $referenceColumn, string $aboutColumn): array
    {
        return DB::table($table)->where($ownerColumn, $user->id)->orderByDesc('created_at')->limit(self::LIMIT)->get()->map(fn ($r) => [
            'type' => $type,
            'reference' => $referenceColumn ? ($r->{$referenceColumn} ?: '—') : 'VR-'.$r->id,
            'about' => (string) ($r->{$aboutColumn} ?? ''),
            'status' => (string) $r->status,
            'filed' => Carbon::parse($r->created_at)->format('Y-m-d'),
            'sort' => (string) $r->created_at,
        ])->all();
    }
}
