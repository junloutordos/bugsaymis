<?php

namespace App\Services\Atlas\Usage;

/** Write-behind buffer for per-hour usage counters. Hour key format: Y-m-d-H (app timezone). */
interface UsageBuffer
{
    public function increment(string $hourKey, string $field, int $by = 1): void;

    /** Return all counters for the hour and remove them from the buffer. @return array<string,int> */
    public function drain(string $hourKey): array;

    /** @return array<int,string> hour keys that currently hold counters */
    public function hourKeys(): array;
}
