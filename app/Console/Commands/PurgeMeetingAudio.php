<?php

namespace App\Console\Commands;

use App\Models\Meetings\Meeting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PurgeMeetingAudio extends Command
{
    protected $signature = 'meetings:purge-audio';
    protected $description = 'Delete meeting audio past its retention date (transcripts and minutes are kept)';

    public function handle(): int
    {
        $count = 0;

        Meeting::whereNotNull('audio_s3_key')
            ->whereNotNull('audio_purge_after')
            ->whereDate('audio_purge_after', '<=', now()->toDateString())
            ->whereNotIn('status', [Meeting::STATUS_RECORDING, Meeting::STATUS_PROCESSING])
            ->each(function (Meeting $m) use (&$count) {
                try {
                    Storage::disk('s3')->delete($m->audio_s3_key);
                    $m->update(['audio_s3_key' => null]);
                    $count++;
                } catch (\Throwable $e) {
                    $this->error("Meeting #{$m->id}: {$e->getMessage()}"); // leave the key so tomorrow's run retries
                }
            });

        $this->info("Purged audio for {$count} meeting(s).");

        return self::SUCCESS;
    }
}
