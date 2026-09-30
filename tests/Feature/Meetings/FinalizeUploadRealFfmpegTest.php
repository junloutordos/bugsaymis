<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use App\Services\Meetings\MeetingRecordingService;
use App\Services\Meetings\MeetingUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** End-to-end with the real ffmpeg: a wav and an mp3 uploaded in pieces become one playable m4a. */
class FinalizeUploadRealFfmpegTest extends TestCase
{
    use RefreshDatabase;

    private function tone(string $path, string $codec, int $seconds): void
    {
        $p = new Process(['ffmpeg', '-nostdin', '-y', '-v', 'error', '-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}", '-c:a', $codec, $path]);
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
    }

    public function test_two_uploaded_files_become_one_m4a_with_the_summed_duration(): void
    {
        if (! (new AudioNormalizer())->available()) {
            $this->markTestSkipped('ffmpeg is not installed in this environment.');
        }
        Storage::fake('s3');
        Queue::fake();

        $dir = sys_get_temp_dir().'/up'.uniqid();
        mkdir($dir);
        $this->tone("{$dir}/a.wav", 'pcm_s16le', 2);
        $this->tone("{$dir}/b.mp3", 'libmp3lame', 3);
        $bytes = [0 => file_get_contents("{$dir}/a.wav"), 1 => file_get_contents("{$dir}/b.mp3")];

        $upload = app(MeetingUploadService::class);
        $m = $upload->start(User::factory()->create(), ['title' => 'Real', 'consent' => true, 'files' => [
            ['name' => 'a.wav', 'size' => strlen($bytes[0]), 'recorded_at' => '2026-10-01T01:00:00Z'],
            ['name' => 'b.mp3', 'size' => strlen($bytes[1]), 'recorded_at' => '2026-10-01T02:00:00Z'],
        ]]);
        $seq = 0;
        foreach ($bytes as $index => $blob) {
            foreach (str_split($blob, 4096) as $piece) {   // split mid-file to prove pieces are re-joined
                $upload->storePart($m, $index, $seq++, 'data:audio/mpeg;base64,'.base64_encode($piece));
            }
        }
        app(MeetingRecordingService::class)->finish($m, $seq);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertEqualsWithDelta(5000, $m->duration_ms, 500);
        $this->assertEqualsWithDelta(0, $m->upload_files[0]['start_ms'], 1);
        $this->assertEqualsWithDelta(2000, $m->upload_files[1]['start_ms'], 300);

        $out = "{$dir}/out.m4a";
        file_put_contents($out, Storage::disk('s3')->get($m->audio_s3_key));
        $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration:stream=codec_name,channels', '-of', 'json', $out]);
        $probe->run();
        $info = json_decode($probe->getOutput(), true);
        $this->assertSame('aac', $info['streams'][0]['codec_name']);
        $this->assertSame(1, $info['streams'][0]['channels']);

        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
}
