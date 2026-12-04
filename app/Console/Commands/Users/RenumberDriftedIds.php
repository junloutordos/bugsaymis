<?php

namespace App\Console\Commands\Users;

use App\Services\Admin\UserIdRenumberService;
use Illuminate\Console\Command;

class RenumberDriftedIds extends Command
{
    protected $signature = 'users:renumber-drifted {--apply : Save the changes (default is a rolled-back dry run)}';

    protected $description = 'One-off: move production user ids 999078-999099 to 518-530';

    /** Production accounts as read on 2026-12-04. Dev reuses some of these ids for other people. */
    private const MAP = [
        999078 => [518, 'Ganoza, Shenna'],
        999087 => [519, 'Nambatac, John Lloyd'],
        999088 => [520, 'Pajaron, Regie'],
        999089 => [521, 'Ebol, Jayson'],
        999091 => [522, 'Lolor, Maira'],
        999092 => [523, 'Cabrera, Christine'],
        999093 => [524, 'Rosales, Lovely Jane'],
        999094 => [525, 'Cuajotor, Nicko'],
        999095 => [526, 'Danuco, John Maynard'],
        999096 => [527, 'Licong, Benedict Joseph'],
        999097 => [528, 'Anciano, Derek Jaleel'],
        999098 => [529, 'Lazada, DJ'],
        999099 => [530, 'Saludes, Precious Isabel'],
    ];

    public function handle(UserIdRenumberService $service): int
    {
        $apply = (bool) $this->option('apply');
        try {
            $report = $service->run(self::MAP, $apply, 517);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($apply) {
            $service->resetCounter();
        }
        $this->line(($apply ? 'APPLIED ' : 'DRY RUN ').json_encode($report));

        return self::SUCCESS;
    }
}
