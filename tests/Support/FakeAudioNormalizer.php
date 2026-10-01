<?php

namespace Tests\Support;

use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Carbon\CarbonImmutable;

class FakeAudioNormalizer extends AudioNormalizer
{
    public bool $isAvailable = true;
    /** Milliseconds of audio the fake reports per input byte. */
    public int $durationScale = 1000;
    public ?float $maxVolumeDb = -10.0;
    /** Simulates a timeout / runtime failure (not an unreadable file). */
    public bool $runtimeFailure = false;
    /** Makes concat() report a length that does not match the parts. */
    public int $concatDriftMs = 0;
    /** @var array<string,string> input content => ISO creation time */
    public array $creationTimes = [];
    /** @var array<string,int> output path => ms */
    private array $durations = [];

    public function available(): bool
    {
        return $this->isAvailable;
    }

    public function normalize(string $inPath, string $outPath): int
    {
        if ($this->runtimeFailure) {
            throw new \RuntimeException('process timed out');
        }
        $content = (string) file_get_contents($inPath);
        if (str_starts_with($content, 'BAD')) {
            throw new AudioNormalizeException('not audio');
        }
        file_put_contents($outPath, "M4A({$content})");

        return $this->durations[$outPath] = strlen($content) * $this->durationScale;
    }

    public function concat(array $m4aPaths, string $outPath): int
    {
        file_put_contents($outPath, implode('+', array_map('file_get_contents', $m4aPaths)));

        return $this->durations[$outPath] = array_sum(array_map(fn ($p) => $this->durations[$p] ?? 0, $m4aPaths)) + $this->concatDriftMs;
    }

    public function maxVolumeDb(string $path): ?float
    {
        return $this->maxVolumeDb;
    }

    public function creationTime(string $path): ?CarbonImmutable
    {
        $iso = $this->creationTimes[(string) file_get_contents($path)] ?? null;

        return $iso ? CarbonImmutable::parse($iso) : null;
    }
}
