<?php

namespace App\Services\Atlas\LiveAccess;

/** In-memory store for tests (same expiry rule as Redis). */
class ArrayPresenceStore implements PresenceStore
{
    /** @var array<string,array> */
    private array $entries = [];

    public function put(string $member, array $entry): void
    {
        $this->entries[$member] = $entry;
    }

    public function forget(string $member): void
    {
        unset($this->entries[$member]);
    }

    public function since(int $timestamp): array
    {
        $from = max($timestamp, now()->timestamp - self::TTL);

        return array_filter($this->entries, fn (array $entry) => ($entry['at'] ?? 0) >= $from);
    }
}
