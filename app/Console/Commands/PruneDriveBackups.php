<?php

namespace App\Console\Commands;

use App\Services\Backup\DriveBackupPruner;
use App\Services\Backup\DriveBackupUploader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneDriveBackups extends Command
{
    protected $signature = 'backup:prune {--apply : Move the listed backups to the Drive trash}';

    protected $description = 'List (or with --apply, trash) the Drive database backups that are past their keeping period';

    public function handle(DriveBackupPruner $pruner, DriveBackupUploader $uploader): int
    {
        $credentialsPath = env('GOOGLE_DRIVE_CREDENTIALS');
        $folderId = env('GOOGLE_DRIVE_FOLDER_ID');
        if (! $credentialsPath || ! $folderId || ! file_exists($credentialsPath)) {
            $this->error('Drive credentials or folder are not configured on this host.');

            return self::FAILURE;
        }

        $service = $uploader->service($credentialsPath);
        ['total' => $total, 'expired' => $expired] = $pruner->plan($service, $folderId);

        $this->line("Backups in the folder: {$total}");
        $this->line('To keep: '.($total - count($expired)).'   Past their keeping period: '.count($expired));

        $byMonth = [];
        foreach ($expired as $file) {
            $month = CarbonImmutable::parse($file->getCreatedTime())->setTimezone(config('app.timezone'))->format('Y-m');
            $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
        }
        foreach ($byMonth as $month => $count) {
            $this->line("  {$month}: {$count}");
        }
        if ($expired !== []) {
            $this->line('Oldest: '.$expired[0]->getName().'   Newest: '.end($expired)->getName());
        }

        if (! $this->option('apply')) {
            $this->info('Nothing was changed. Run again with --apply to move them to the trash.');

            return self::SUCCESS;
        }

        $result = $pruner->trash($service, $expired);
        $this->info("Moved to trash: {$result['trashed']}");
        Log::info("Drive backups moved to trash: {$result['trashed']}");
        foreach ($result['failed'] as $name => $reason) {
            $this->error("Not removed: {$name}: {$reason}");
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
