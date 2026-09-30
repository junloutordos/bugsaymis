<?php

namespace App\Console\Commands;

use App\Models\Meetings\Meeting;
use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class NormalizeMeetingAudio extends Command
{
    protected $signature = 'meetings:normalize-audio {meeting : Meeting id}';
    protected $description = 'Convert a legacy raw-WebM meeting recording to m4a so it plays on every device';

    public function handle(AudioNormalizer $normalizer): int
    {
        $m = Meeting::findOrFail($this->argument('meeting'));
        if (! $m->audio_s3_key || $m->audio_format === 'm4a') {
            $this->error('Nothing to convert: no stored audio or already m4a.');

            return self::FAILURE;
        }

        $disk = Storage::disk('s3');
        $raw = $disk->get($m->audio_s3_key);
        if (! is_string($raw)) {
            $this->error('Could not read the stored audio.');

            return self::FAILURE;
        }

        $in = tempnam(sys_get_temp_dir(), 'mtg');
        $out = tempnam(sys_get_temp_dir(), 'm4a');
        try {
            file_put_contents($in, $raw);
            $normalizer->normalize($in, $out);
            $key = "meetings/{$m->id}/audio.m4a";
            $fh = fopen($out, 'rb');
            $ok = $disk->put($key, $fh) === true;
            fclose($fh);
            clearstatcache(true, $out);
            if (! $ok || $disk->size($key) !== filesize($out)) {
                $this->error('Could not store the converted audio; the original was kept.');

                return self::FAILURE;
            }
            $old = $m->audio_s3_key;
            $m->update(['audio_s3_key' => $key, 'audio_format' => 'm4a']);
            $disk->delete($old);
            $this->info("Meeting #{$m->id} converted to m4a.");

            return self::SUCCESS;
        } catch (AudioNormalizeException $e) {
            $this->error('Conversion failed, the original was kept: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }
}
