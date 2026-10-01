<?php

namespace App\Console\Commands;

use App\Models\Meetings\Meeting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PurgeMeetingAudio extends Command
{
    protected $signature = 'meetings:purge-audio';
    protected $description = 'Delete meeting audio (assembled file and any leftover chunks) past its retention date; transcripts and minutes are kept';

    public function handle(): int
    {
        $count = 0;
        $disk = Storage::disk('s3');

        Meeting::whereNotNull('audio_purge_after')
            ->whereDate('audio_purge_after', '<=', now()->toDateString())
            ->whereNotIn('status', [Meeting::STATUS_RECORDING, Meeting::STATUS_PROCESSING])
            ->each(function (Meeting $m) use (&$count, $disk) {
                try {
                    // s3 is configured with 'throw' => false, so a failed delete returns false rather than
                    // throwing. Only forget the key once storage confirms — otherwise the object is orphaned.
                    $ok = $disk->deleteDirectory("meetings/{$m->id}");
                    if ($m->audio_s3_key) {
                        $ok = $disk->delete($m->audio_s3_key) && $ok;
                    }
                    if (! $ok) {
                        throw new \RuntimeException('storage reported the delete failed');
                    }

                    $m->chunks()->delete();
                    $update = ['audio_s3_key' => null, 'audio_purge_after' => null];
                    if ($m->status === Meeting::STATUS_PENDING) {
                        $update += ['status' => Meeting::STATUS_FAILED, 'stage' => null, 'error_message' => 'Not transcribed in time; the audio was deleted.'];
                    }
                    $m->update($update);
                    $count++;
                } catch (\Throwable $e) {
                    $this->error("Meeting #{$m->id}: {$e->getMessage()}"); // key kept, so tomorrow's run retries
                }
            });

        $this->info("Purged audio for {$count} meeting(s).");

        return self::SUCCESS;
    }
}
