<?php

namespace App\Services\Meetings;

use Carbon\CarbonImmutable;
use Symfony\Component\Process\Process;

/** ffmpeg/ffprobe wrapper. Queue/CLI only: FPM disables proc_open. */
class AudioNormalizer
{
    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 900) {}

    public function available(): bool
    {
        try {
            $p = new Process([$this->ffmpeg, '-version']);
            $p->run();

            return $p->isSuccessful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Converts any audio/video file to mono AAC m4a; returns the duration in ms. */
    public function normalize(string $inPath, string $outPath): int
    {
        $this->run([$this->ffmpeg, '-nostdin', '-y', '-v', 'error', '-i', $inPath, '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'aac',
            '-b:a', '48k', '-movflags', '+faststart', '-f', 'mp4', $outPath]);

        return $this->durationMs($outPath);
    }

    /** Joins m4a files that share identical codec parameters (all came from normalize()). */
    public function concat(array $m4aPaths, string $outPath): int
    {
        $list = tempnam(sys_get_temp_dir(), 'cat');
        try {
            file_put_contents($list, implode("\n", array_map(
                fn ($p) => "file '".str_replace("'", "'\\''", $p)."'", $m4aPaths
            ))."\n");
            $this->run([$this->ffmpeg, '-nostdin', '-y', '-v', 'error', '-f', 'concat', '-safe', '0', '-i', $list,
                '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $outPath]);
        } finally {
            @unlink($list);
        }

        return $this->durationMs($outPath);
    }

    public function creationTime(string $path): ?CarbonImmutable
    {
        try {
            $tag = $this->probe($path)['format']['tags']['creation_time'] ?? null;

            return $tag ? CarbonImmutable::parse($tag) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Loudest sample in dB (e.g. -3.2); null when it cannot be measured. Silence is well below -50. */
    public function maxVolumeDb(string $path): ?float
    {
        try {
            $p = new Process([$this->ffmpeg, '-nostdin', '-v', 'info', '-i', $path, '-af', 'volumedetect', '-vn', '-f', 'null', '-']);
            $p->setTimeout($this->timeout);
            $p->run();

            return preg_match('/max_volume:\s*(-?[\d.]+|-inf)\s*dB/', $p->getErrorOutput(), $m)
                ? ($m[1] === '-inf' ? -120.0 : (float) $m[1])
                : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function durationMs(string $path): int
    {
        $seconds = (float) ($this->probe($path)['format']['duration'] ?? 0);
        if ($seconds <= 0) {
            throw new AudioNormalizeException('The converted audio has no duration.');
        }

        return (int) round($seconds * 1000);
    }

    private function probe(string $path): array
    {
        $out = $this->run([$this->ffprobe, '-v', 'error', '-print_format', 'json', '-show_format', $path]);

        return json_decode($out, true) ?: [];
    }

    private function run(array $command): string
    {
        $p = new Process($command);
        $p->setTimeout($this->timeout);
        // A timeout or a failure to start ffmpeg is NOT an unreadable file: let it propagate so the queue retries.
        $p->run();
        if (! $p->isSuccessful()) {
            throw new AudioNormalizeException(trim($p->getErrorOutput()) ?: 'ffmpeg failed.');
        }

        return $p->getOutput();
    }
}
