<?php

namespace Tests\Feature\Meetings;

use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AudioNormalizerTest extends TestCase
{
    private AudioNormalizer $n;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->n = new AudioNormalizer();
        if (! $this->n->available()) {
            $this->markTestSkipped('ffmpeg is not installed in this environment.');
        }
        $this->dir = sys_get_temp_dir().'/norm'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob($this->dir.'/*'));
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function make(string $name, array $args): string
    {
        $path = "{$this->dir}/{$name}";
        $p = new Process(array_merge(['ffmpeg', '-nostdin', '-y', '-v', 'error'], $args, [$path]));
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return $path;
    }

    private function tone(string $name, string $codec, float $seconds = 2): string
    {
        return $this->make($name, ['-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}", '-c:a', $codec]);
    }

    public function test_normalises_webm_mp3_wav_and_mp4_with_video(): void
    {
        $cases = [
            $this->tone('a.webm', 'libopus'),
            $this->tone('a.mp3', 'libmp3lame'),
            $this->tone('a.wav', 'pcm_s16le'),
            $this->make('a.mp4', ['-f', 'lavfi', '-i', 'color=c=black:s=64x64:d=2', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-c:v', 'mpeg4', '-c:a', 'aac', '-shortest']),
        ];
        foreach ($cases as $in) {
            $out = "{$this->dir}/out-".basename($in).'.m4a';
            $ms = $this->n->normalize($in, $out);
            $this->assertEqualsWithDelta(2000, $ms, 300, basename($in));
            $this->assertGreaterThan(0, filesize($out));
        }
    }

    public function test_rejects_non_audio(): void
    {
        $txt = "{$this->dir}/fake.mp3";
        file_put_contents($txt, 'this is not audio');
        $this->expectException(AudioNormalizeException::class);
        $this->n->normalize($txt, "{$this->dir}/o.m4a");
    }

    public function test_concat_sums_durations(): void
    {
        $a = "{$this->dir}/a.m4a";
        $b = "{$this->dir}/b.m4a";
        $this->n->normalize($this->tone('a.wav', 'pcm_s16le', 2), $a);
        $this->n->normalize($this->tone('b.wav', 'pcm_s16le', 3), $b);
        $ms = $this->n->concat([$a, $b], "{$this->dir}/joined.m4a");
        $this->assertEqualsWithDelta(5000, $ms, 400);
    }

    public function test_creation_time_is_null_when_the_tag_is_absent(): void
    {
        $this->assertNull($this->n->creationTime($this->tone('a.wav', 'pcm_s16le')));
    }

    public function test_files_with_different_sample_rates_join_without_losing_audio(): void
    {
        $a = $this->make('a44.wav', ['-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=44100:duration=2', '-c:a', 'pcm_s16le']);
        $b = $this->make('b16.wav', ['-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=16000:duration=3', '-c:a', 'pcm_s16le']);
        $this->n->normalize($a, "{$this->dir}/a.m4a");
        $this->n->normalize($b, "{$this->dir}/b.m4a");

        $ms = $this->n->concat(["{$this->dir}/a.m4a", "{$this->dir}/b.m4a"], "{$this->dir}/joined.m4a");

        $this->assertEqualsWithDelta(5000, $ms, 300);
    }

    public function test_a_timeout_is_not_reported_as_an_unreadable_file(): void
    {
        $slow = new AudioNormalizer('ffmpeg', 'ffprobe', 0.001);
        $in = $this->tone('t.wav', 'pcm_s16le');

        try {
            $slow->normalize($in, "{$this->dir}/o.m4a");
            $this->fail('expected a timeout');
        } catch (AudioNormalizeException $e) {
            $this->fail('a timeout must not be an AudioNormalizeException: '.$e->getMessage());
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException $e) {
            $this->assertTrue(true);
        }
    }

    public function test_max_volume_separates_silence_from_a_tone(): void
    {
        $silent = $this->make('silent.wav', ['-f', 'lavfi', '-i', 'anullsrc=r=16000:cl=mono', '-t', '2', '-c:a', 'pcm_s16le']);
        $tone = $this->tone('tone.wav', 'pcm_s16le');

        $this->assertLessThan(-50, $this->n->maxVolumeDb($silent));
        $this->assertGreaterThan(-30, $this->n->maxVolumeDb($tone));
        $this->assertNull($this->n->maxVolumeDb("{$this->dir}/missing.wav"));
    }
}
